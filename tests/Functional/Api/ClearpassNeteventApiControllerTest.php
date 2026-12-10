<?php

namespace App\Tests\Functional\Api;

use App\Entity\ApiToken;
use App\Entity\ClearpassAuthLog;
use App\Entity\ClearpassNeteventCapture;
use App\Entity\ClearpassServer;
use App\Message\ProcessClearpassNeteventsMessage;
use App\MessageHandler\ProcessClearpassNeteventsMessageHandler;
use App\Tests\Functional\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

class ClearpassNeteventApiControllerTest extends AppWebTestCase
{
    private const ROUTE = 'api_clearpass_netevents_capture';
    private const TOKEN = 'netevents-token';

    private const BATCH =
        "1796910755,auth,{\"session_id\":\"R-test-1\",\"mac\":\"9c934eb69fde\",\"timestamp\":1796910755,\"auth_status\":\"MAB\",\"auth_method\":\"MAC-AUTH\",\"nad_ip\":\"10.254.80.2\",\"nas_port_id\":\"2/1/6\",\"roles\":[\"[User Authenticated]\"],\"enfprofiles\":[\"CX_DUR_TUN_PRINT\"],\"service\":\"DashDDI GC CX Port DUR Access\",\"username\":\"9c934eb69fde\"}\n" .
        "1796910800,radius_acct,{\"session_id\":\"R-test-1\",\"acct_id\":\"002F00000095\",\"calling_station_id\":\"9c934eb69fde\",\"framed_ip\":\"192.168.22.19\",\"nad_ip\":\"10.254.80.2\",\"nas_port_id\":\"2/1/6\",\"nas_port_type\":\"Ethernet\",\"duration\":45}\n" .
        "1796910841,heartbeat,{\"timestamp\": 1796910841}\n";

    private KernelBrowser $tokenClient;

    protected function setUp(): void
    {
        parent::setUp();
        // Second client with no SAML session, so only the API token authenticates.
        $this->tokenClient = new KernelBrowser(static::$kernel);
        $this->tokenClient->disableReboot();

        // Start from a known server count; the transaction rollback restores fixtures.
        $this->em->createQuery('DELETE FROM ' . ClearpassServer::class)->execute();
    }

    private function makeServer(string $name = 'cppm', bool $capture = false): ClearpassServer
    {
        $server = (new ClearpassServer())->setName($name)->setApiUrl('https://cppm.example.com')
            ->setClientId('dashddi')->setCaptureNetevents($capture);
        $this->em->persist($server);
        $this->em->flush();
        return $server;
    }

    private function makeToken(string $raw = self::TOKEN, array $routes = [self::ROUTE]): void
    {
        $this->em->persist((new ApiToken())
            ->setName('ClearPass netevents ' . $raw)
            ->setTokenHash(hash('sha256', $raw))
            ->setOwnerIdentifier('owner@example.com')
            ->setAllowedRoutes($routes)
            ->setAllowedCidrs(['127.0.0.1']));
        $this->em->flush();
    }

    private function post(string $body, string $query = '', array $server = []): array
    {
        $this->em->clear();
        $this->tokenClient->request('POST', '/api/clearpass/netevents' . $query, [], [], $server + [
            'HTTP_AUTHORIZATION'        => 'Basic ' . base64_encode('api:' . self::TOKEN),
            'HTTP_X_NETEVENTS_FILENAME' => '1796910755-5-NE_17-772921.gz',
        ], $body);
        return json_decode($this->tokenClient->getResponse()->getContent(), true) ?? [];
    }

    private function responseCode(): int
    {
        return $this->tokenClient->getResponse()->getStatusCode();
    }

    private function queuedMessageCount(): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'priority' AND body LIKE '%ProcessClearpassNeteventsMessage%'"
        );
    }

    private function captureCount(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM clearpass_netevent_capture');
    }

    public function testGzipBatchIsQueuedAndHeartbeatTimeRecorded(): void
    {
        $server = $this->makeServer();
        $this->makeToken();
        $before = $this->queuedMessageCount();

        $json = $this->post(gzencode(self::BATCH));

        $this->assertSame(200, $this->responseCode());
        $this->assertTrue($json['queued']);
        $this->assertSame($before + 1, $this->queuedMessageCount());
        $this->assertNotNull($this->em->find(ClearpassServer::class, $server->getId())->getLastNeteventAt());
    }

    public function testHandlerCreatesOneAuthLogFromAuthAndAccountingEvents(): void
    {
        $server  = $this->makeServer();
        $handler = static::getContainer()->get(ProcessClearpassNeteventsMessageHandler::class);

        $handler(new ProcessClearpassNeteventsMessage($server->getId(), base64_encode(self::BATCH), 'test.gz'));
        // Processing the same batch again (e.g. a Messenger retry) must not duplicate rows.
        $handler(new ProcessClearpassNeteventsMessage($server->getId(), base64_encode(self::BATCH), 'test.gz'));

        $this->em->clear();
        $logs = $this->em->getRepository(ClearpassAuthLog::class)->findBy(['cppmSessionId' => 'R-test-1']);
        $this->assertCount(1, $logs);
        $this->assertSame('002F00000095|9c934eb69fde', $logs[0]->getSessionId());
        $this->assertSame('9c:93:4e:b6:9f:de', $logs[0]->getMacAddress());
        $this->assertSame('192.168.22.19', $logs[0]->getIpAddress());
        $this->assertSame('2/1/6', $logs[0]->getNasPortId());
        $this->assertSame('MAC-AUTH', $logs[0]->getAuthProtocol());
        $this->assertSame($server->getId(), $logs[0]->getClearpassServer()->getId());
    }

    public function testHandlerMergesNeteventsRowIntoPulledRowForTheSameSession(): void
    {
        $server = $this->makeServer();
        $this->em->persist((new ClearpassAuthLog('002F00000095|9c934eb69fde', '9c:93:4e:b6:9f:de', new \DateTimeImmutable('@1796912000')))
            ->setClearpassServer($server)
            ->setAuthProtocol('Ethernet'));
        $this->em->flush();

        $handler  = static::getContainer()->get(ProcessClearpassNeteventsMessageHandler::class);
        [$auth, $acct] = explode("\n", self::BATCH);
        // The auth event alone creates a row under the request ID...
        $handler(new ProcessClearpassNeteventsMessage($server->getId(), base64_encode($auth), 'a.gz'));
        // ...and accounting then folds it into the row the pull created.
        $handler(new ProcessClearpassNeteventsMessage($server->getId(), base64_encode($acct), 'b.gz'));

        $this->em->clear();
        $logs = $this->em->getRepository(ClearpassAuthLog::class)->findBy(['macAddress' => '9c:93:4e:b6:9f:de']);
        $this->assertCount(1, $logs);
        $this->assertSame('002F00000095|9c934eb69fde', $logs[0]->getSessionId());
        $this->assertSame('R-test-1', $logs[0]->getCppmSessionId());
        $this->assertSame('MAC-AUTH', $logs[0]->getAuthProtocol());
        $this->assertSame(1796910755, $logs[0]->getAuthTimestamp()->getTimestamp());
    }

    public function testRawRequestIsCapturedOnlyWhenServerHasCaptureEnabled(): void
    {
        $this->makeServer(capture: false);
        $this->makeToken();
        $before = $this->captureCount();

        $this->post(gzencode(self::BATCH));
        $this->assertSame($before, $this->captureCount());

        $this->em->createQuery('UPDATE ' . ClearpassServer::class . ' s SET s.captureNetevents = true')->execute();
        $this->post(gzencode(self::BATCH));

        $this->assertSame($before + 1, $this->captureCount());
        $this->em->clear();
        $capture = $this->em->getRepository(ClearpassNeteventCapture::class)->findOneBy([], ['id' => 'DESC']);
        $this->assertSame(ClearpassNeteventCapture::ENCODING_BASE64, $capture->getBodyEncoding());
        $this->assertSame(self::BATCH, gzdecode(base64_decode($capture->getBody())));
        $this->assertSame(['[redacted]'], $capture->getHeaders()['authorization']);
    }

    public function testServerQueryParameterSelectsAmongSeveralServers(): void
    {
        $this->makeServer('first');
        $second = $this->makeServer('second');
        $this->makeToken();

        $this->post(gzencode(self::BATCH));
        $this->assertSame(422, $this->responseCode());

        $this->post(gzencode(self::BATCH), '?server=' . $second->getId());
        $this->assertSame(200, $this->responseCode());
        $this->assertNotNull($this->em->find(ClearpassServer::class, $second->getId())->getLastNeteventAt());
    }

    public function testNoConfiguredServerOrUnknownIdIsRejected(): void
    {
        $this->makeToken();

        $this->post(gzencode(self::BATCH));
        $this->assertSame(422, $this->responseCode());

        $this->makeServer();
        $this->post(gzencode(self::BATCH), '?server=999999');
        $this->assertSame(422, $this->responseCode());
    }

    public function testCorruptGzipIsRejectedAndNotQueued(): void
    {
        $this->makeServer();
        $this->makeToken();
        $before = $this->queuedMessageCount();

        $this->post("\x1f\x8b" . 'garbage');

        $this->assertSame(400, $this->responseCode());
        $this->assertSame($before, $this->queuedMessageCount());
    }

    public function testRequestWithoutCredentialsIsRejected(): void
    {
        $this->makeServer();
        $this->em->clear();

        $this->tokenClient->request('POST', '/api/clearpass/netevents', [], [], [], gzencode(self::BATCH));

        $this->assertSame(401, $this->responseCode());
    }

    public function testTokenNotAllowedOnRouteIsRejected(): void
    {
        $this->makeServer();
        $this->makeToken(self::TOKEN, ['api_hosts_index']);

        $this->post(gzencode(self::BATCH));

        $this->assertSame(401, $this->responseCode());
    }
}
