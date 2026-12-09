<?php

namespace App\Tests\Functional\Api;

use App\Entity\ApiToken;
use App\Entity\ClearpassNeteventCapture;
use App\Tests\Functional\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

class ClearpassNeteventApiControllerTest extends AppWebTestCase
{
    private const ROUTE = 'api_clearpass_netevents_capture';

    private KernelBrowser $tokenClient;

    protected function setUp(): void
    {
        parent::setUp();
        // Second client with no SAML session, so only the API token authenticates.
        $this->tokenClient = new KernelBrowser(static::$kernel);
        $this->tokenClient->disableReboot();
    }

    private function makeToken(string $raw, array $routes = [self::ROUTE]): void
    {
        $this->em->persist((new ApiToken())
            ->setName('ClearPass netevents ' . $raw)
            ->setTokenHash(hash('sha256', $raw))
            ->setOwnerIdentifier('owner@example.com')
            ->setAllowedRoutes($routes)
            ->setAllowedCidrs(['127.0.0.1']));
        $this->em->flush();
    }

    private function post(string $body, array $server): void
    {
        $this->em->clear();
        $this->tokenClient->request('POST', '/api/clearpass/netevents', [], [], $server, $body);
    }

    private function latestCapture(): ?ClearpassNeteventCapture
    {
        $this->em->clear();
        return $this->em->getRepository(ClearpassNeteventCapture::class)->findOneBy([], ['id' => 'DESC']);
    }

    public function testBasicAuthPostIsStoredVerbatimWithAuthorizationRedacted(): void
    {
        $this->makeToken('netevents-token-1');
        $xml = '<?xml version="1.0"?><netevents><event mac="aa:bb:cc:dd:ee:ff"/></netevents>';

        $this->post($xml, [
            'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('clearpass:netevents-token-1'),
            'CONTENT_TYPE'       => 'application/xml',
            'HTTP_X_CUSTOM'      => 'hello',
        ]);

        $this->assertSame(200, $this->tokenClient->getResponse()->getStatusCode());

        $capture = $this->latestCapture();
        $this->assertNotNull($capture);
        $this->assertSame('POST', $capture->getMethod());
        $this->assertSame($xml, $capture->getBody());
        $this->assertSame(ClearpassNeteventCapture::ENCODING_RAW, $capture->getBodyEncoding());
        $this->assertSame(strlen($xml), $capture->getBodySize());
        $this->assertSame('application/xml', $capture->getContentType());
        $this->assertSame(['hello'], $capture->getHeaders()['x-custom']);
        $this->assertSame(['[redacted]'], $capture->getHeaders()['authorization']);
        $this->assertFalse($capture->isTruncated());
    }

    public function testBinaryBodyIsStoredAsBase64(): void
    {
        $this->makeToken('netevents-token-2');
        $gzip = gzencode('<netevents/>');

        $this->post($gzip, [
            'HTTP_AUTHORIZATION'    => 'Bearer netevents-token-2',
            'CONTENT_TYPE'          => 'application/xml',
            'HTTP_CONTENT_ENCODING' => 'gzip',
        ]);

        $this->assertSame(200, $this->tokenClient->getResponse()->getStatusCode());

        $capture = $this->latestCapture();
        $this->assertSame(ClearpassNeteventCapture::ENCODING_BASE64, $capture->getBodyEncoding());
        $this->assertSame($gzip, base64_decode($capture->getBody()));
    }

    public function testRequestWithoutCredentialsIsRejectedAndNotStored(): void
    {
        $before = $this->latestCapture()?->getId();

        $this->post('<netevents/>', ['CONTENT_TYPE' => 'application/xml']);

        $this->assertSame(401, $this->tokenClient->getResponse()->getStatusCode());
        $this->assertSame($before, $this->latestCapture()?->getId());
    }

    public function testPruneKeepsOnlyTheNewestCaptures(): void
    {
        $repo = $this->em->getRepository(ClearpassNeteventCapture::class);
        $repo->pruneToNewest(0);

        $ids = [];
        foreach (['a', 'b', 'c'] as $body) {
            $capture = new ClearpassNeteventCapture('POST', '/api/clearpass/netevents', $body, ClearpassNeteventCapture::ENCODING_RAW, 1);
            $this->em->persist($capture);
            $this->em->flush();
            $ids[] = $capture->getId();
        }

        $this->assertSame(1, $repo->pruneToNewest(2));
        $this->em->clear();

        $remaining = array_map(fn($c) => $c->getId(), $repo->findBy([], ['id' => 'ASC']));
        $this->assertSame([$ids[1], $ids[2]], $remaining);
    }

    public function testTokenNotAllowedOnRouteIsRejected(): void
    {
        $this->makeToken('netevents-token-3', ['api_hosts_list']);

        $this->post('<netevents/>', [
            'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('clearpass:netevents-token-3'),
        ]);

        $this->assertSame(401, $this->tokenClient->getResponse()->getStatusCode());
    }
}
