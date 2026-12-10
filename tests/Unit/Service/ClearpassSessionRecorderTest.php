<?php

namespace App\Tests\Unit\Service;

use App\Entity\ClearpassAuthLog;
use App\Entity\ClearpassServer;
use App\Entity\NetworkInterface;
use App\Entity\SwitchPortLog;
use App\Repository\ClearpassAuthLogRepository;
use App\Repository\NetworkInterfaceRepository;
use App\Service\ClearpassSessionRecorder;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

class ClearpassSessionRecorderTest extends TestCase
{
    private const MAC     = '9c:93:4e:b6:9f:de';
    private const RAW_MAC = '9c934eb69fde';

    private ClearpassServer $server;
    /** @var object[] */
    private array $persisted = [];

    protected function setUp(): void
    {
        $this->server    = (new ClearpassServer())->setName('cppm');
        $this->persisted = [];
    }

    /**
     * @param array<string, ClearpassAuthLog> $existing
     * @param array<string, NetworkInterface> $ifaces
     */
    private function recorder(array $existing = [], array $ifaces = []): ClearpassSessionRecorder
    {
        $logRepo = $this->createStub(ClearpassAuthLogRepository::class);
        $logRepo->method('findBySessionIds')->willReturn($existing);

        $ifaceRepo = $this->createStub(NetworkInterfaceRepository::class);
        $ifaceRepo->method('findByMacs')->willReturn($ifaces);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(function (object $o) { $this->persisted[] = $o; });

        return new ClearpassSessionRecorder($logRepo, $ifaceRepo, $em);
    }

    private function persistedOf(string $class): array
    {
        return array_values(array_filter($this->persisted, fn($o) => $o instanceof $class));
    }

    private function authEvent(array $overrides = []): array
    {
        return ['timestamp' => 1796910760, 'type' => 'auth', 'data' => array_merge([
            'session_id'  => 'R0019f893-17-6b1aaea3',
            'mac'         => self::RAW_MAC,
            'timestamp'   => 1796910755,
            'auth_status' => 'MAB',
            'auth_method' => 'MAC-AUTH',
            'username'    => self::RAW_MAC,
            'service'     => 'DashDDI GC CX Port DUR Access',
            'nad_ip'      => '10.254.80.2',
            'nas_port_id' => '2/1/6',
            'roles'       => ['[User Authenticated]'],
            'enfprofiles' => ['GC MAC Auth Username adjustment - DashDDI', 'CX_DUR_TUN_PRINT'],
            'ip'          => '',
            'vlan'        => '',
        ], $overrides)];
    }

    private function acctEvent(array $overrides = []): array
    {
        return ['timestamp' => 1796911000, 'type' => 'radius_acct', 'data' => array_merge([
            'session_id'         => 'R0019f893-17-6b1aaea3',
            'calling_station_id' => self::RAW_MAC,
            'framed_ip'          => '192.168.22.19',
            'nad_ip'             => '10.254.80.2',
            'nas_port_id'        => '2/1/6',
            'nas_port_type'      => 'Ethernet',
            'username'           => 'acct-user',
            'duration'           => 100,
        ], $overrides)];
    }

    public function testAuthEventCreatesLogWithMappedFields(): void
    {
        $result = $this->recorder()->ingestNetevents($this->server, [$this->authEvent()]);

        $this->assertSame(['created' => 1, 'updated' => 0, 'skipped' => 0], $result);
        [$log] = $this->persistedOf(ClearpassAuthLog::class);
        $this->assertSame('R0019f893-17-6b1aaea3', $log->getSessionId());
        $this->assertSame(self::MAC, $log->getMacAddress());
        $this->assertSame(1796910755, $log->getAuthTimestamp()->getTimestamp());
        $this->assertSame('MAC-AUTH', $log->getAuthProtocol());
        $this->assertSame('DashDDI GC CX Port DUR Access', $log->getService());
        $this->assertSame('10.254.80.2', $log->getNasIp());
        $this->assertSame('2/1/6', $log->getNasPortId());
        $this->assertSame('[User Authenticated]', $log->getRole());
        $this->assertSame('GC MAC Auth Username adjustment - DashDDI, CX_DUR_TUN_PRINT', $log->getEnforcementProfile());
        $this->assertNull($log->getIpAddress());
        $this->assertNull($log->getVlan());
        $this->assertSame($this->server, $log->getClearpassServer());
    }

    public function testAccountingEnrichesExistingLogWithoutOverwritingAuthFields(): void
    {
        $existing = (new ClearpassAuthLog('R0019f893-17-6b1aaea3', self::MAC, new \DateTimeImmutable('@1796910755')))
            ->setUsername('auth-user')
            ->setRole('[User Authenticated]');

        $result = $this->recorder(['R0019f893-17-6b1aaea3' => $existing])->ingestNetevents($this->server, [
            $this->acctEvent(['aruba_user_vlan' => '128', 'aruba_user_role' => 'eduroam']),
        ]);

        $this->assertSame(['created' => 0, 'updated' => 1, 'skipped' => 0], $result);
        $this->assertSame([], $this->persistedOf(ClearpassAuthLog::class));
        $this->assertSame('192.168.22.19', $existing->getIpAddress());
        $this->assertSame('128', $existing->getVlan());
        $this->assertSame('[User Authenticated]', $existing->getRole());
        $this->assertSame('auth-user', $existing->getUsername());
    }

    public function testAuthAndAccountingInOneBatchShareOneLog(): void
    {
        $result = $this->recorder()->ingestNetevents($this->server, [$this->authEvent(), $this->acctEvent()]);

        $this->assertSame(['created' => 1, 'updated' => 1, 'skipped' => 0], $result);
        [$log] = $this->persistedOf(ClearpassAuthLog::class);
        $this->assertSame('192.168.22.19', $log->getIpAddress());
        $this->assertSame(self::RAW_MAC, $log->getUsername());
    }

    public function testAccountingWithoutStartTimeDerivesStartFromDuration(): void
    {
        $this->recorder()->ingestNetevents($this->server, [$this->acctEvent()]);

        [$log] = $this->persistedOf(ClearpassAuthLog::class);
        $this->assertSame(1796911000 - 100, $log->getAuthTimestamp()->getTimestamp());
    }

    public function testAccountingStartTimeWinsOverDuration(): void
    {
        $this->recorder()->ingestNetevents($this->server, [$this->acctEvent(['start_time' => 1796900000])]);

        [$log] = $this->persistedOf(ClearpassAuthLog::class);
        $this->assertSame(1796900000, $log->getAuthTimestamp()->getTimestamp());
    }

    public function testWirelessAccountingIgnoresPortZero(): void
    {
        $this->recorder()->ingestNetevents($this->server, [
            $this->acctEvent(['nas_port_type' => 'Wireless-802.11', 'nas_port_id' => '0']),
        ]);

        [$log] = $this->persistedOf(ClearpassAuthLog::class);
        $this->assertNull($log->getNasPortId());
    }

    public function testFailedAuthOtherTypesAndIncompleteEventsAreSkipped(): void
    {
        $result = $this->recorder()->ingestNetevents($this->server, [
            $this->authEvent(['auth_status' => 'Failed']),
            ['timestamp' => 1, 'type' => 'ipmac', 'data' => ['mac' => self::RAW_MAC, 'ip' => '10.0.0.1']],
            ['timestamp' => 1, 'type' => 'heartbeat', 'data' => ['timestamp' => 1]],
            $this->authEvent(['session_id' => '']),
            $this->authEvent(['mac' => 'not-a-mac']),
        ]);

        $this->assertSame(['created' => 0, 'updated' => 0, 'skipped' => 5], $result);
        $this->assertSame([], $this->persisted);
    }

    public function testNewerAuthUpdatesInterfaceAndLogsSwitchPort(): void
    {
        $iface = (new NetworkInterface())->setMacAddress(self::MAC);

        $this->recorder([], [self::MAC => $iface])->ingestNetevents($this->server, [$this->authEvent()]);

        [$log] = $this->persistedOf(ClearpassAuthLog::class);
        $this->assertSame($iface, $log->getNetworkInterface());
        $this->assertSame(1796910755, $iface->getLastAuthAt()->getTimestamp());
        $this->assertSame('10.254.80.2', $iface->getSwitchIp());
        $this->assertSame('2/1/6', $iface->getSwitchPort());

        [$portLog] = $this->persistedOf(SwitchPortLog::class);
        $this->assertSame('2/1/6', $portLog->getSwitchPort());
    }

    public function testOlderSessionDoesNotMoveInterfaceBackwards(): void
    {
        $iface = (new NetworkInterface())->setMacAddress(self::MAC)
            ->setLastAuthAt(new \DateTimeImmutable('@1796999999'))
            ->setSwitchIp('10.1.1.1')
            ->setSwitchPort('1/1/1');

        $this->recorder([], [self::MAC => $iface])->ingestNetevents($this->server, [$this->authEvent()]);

        $this->assertSame('10.1.1.1', $iface->getSwitchIp());
        $this->assertSame('1/1/1', $iface->getSwitchPort());
        $this->assertSame([], $this->persistedOf(SwitchPortLog::class));
    }

    public function testLongListsAreTruncatedToColumnLength(): void
    {
        $this->recorder()->ingestNetevents($this->server, [
            $this->authEvent(['enfprofiles' => array_fill(0, 40, 'Some Long Enforcement Profile Name')]),
        ]);

        [$log] = $this->persistedOf(ClearpassAuthLog::class);
        $this->assertSame(255, mb_strlen($log->getEnforcementProfile()));
    }

    public function testNormaliseMacAcceptsCommonFormats(): void
    {
        $this->assertSame(self::MAC, ClearpassSessionRecorder::normaliseMac('9C-93-4E-B6-9F-DE'));
        $this->assertSame(self::MAC, ClearpassSessionRecorder::normaliseMac(self::RAW_MAC));
        $this->assertSame('', ClearpassSessionRecorder::normaliseMac('9c934eb69f'));
    }
}
