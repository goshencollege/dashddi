<?php

namespace App\Service;

use App\Entity\ClearpassAuthLog;
use App\Entity\ClearpassServer;
use App\Entity\NetworkInterface;
use App\Entity\SwitchPortLog;
use App\Enum\SwitchPortLogSource;
use App\Repository\ClearpassAuthLogRepository;
use App\Repository\NetworkInterfaceRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Turns ClearPass session data into ClearpassAuthLog rows and keeps the matching
 * interface's last-auth/switch-port fields current. Shared by the netevents push
 * (ingestNetevents) and the Insight API pull (updateInterface, normaliseMac).
 */
class ClearpassSessionRecorder
{
    public const TYPE_AUTH        = 'auth';
    public const TYPE_RADIUS_ACCT = 'radius_acct';

    public function __construct(
        private readonly ClearpassAuthLogRepository $logRepo,
        private readonly NetworkInterfaceRepository $ifaceRepo,
        private readonly EntityManagerInterface     $em,
    ) {}

    /**
     * Creates or updates one auth log per session from `auth` and `radius_acct` events.
     * Other event types, failed authentications and events without a session ID or MAC
     * are skipped. Does not flush.
     *
     * Sessions are keyed the way the Insight pull keys them (`<acct_id>|<mac>`) as soon
     * as an accounting event supplies the Acct-Session-Id, so a session seen by both the
     * pull and netevents is stored once. Before that, the key is ClearPass's request ID,
     * which is also kept in cppmSessionId so later events can find the row.
     *
     * @param  list<array{timestamp: int, type: string, data: array}> $events
     * @return array{created: int, updated: int, skipped: int}
     */
    public function ingestNetevents(ClearpassServer $server, array $events): array
    {
        $created = $updated = $skipped = 0;

        $relevant = [];
        foreach ($events as $event) {
            $cppmId = (string) ($event['data']['session_id'] ?? '');
            $mac    = self::normaliseMac(self::eventMac($event));
            $failed = $event['type'] === self::TYPE_AUTH && ($event['data']['auth_status'] ?? '') === 'Failed';

            if (!in_array($event['type'], [self::TYPE_AUTH, self::TYPE_RADIUS_ACCT], true)
                || $cppmId === '' || $mac === '' || $failed) {
                $skipped++;
                continue;
            }
            $relevant[] = ['event' => $event, 'cppmId' => $cppmId, 'mac' => $mac, 'pullKey' => self::pullKey($event, $mac)];
        }

        if ($relevant === []) {
            return ['created' => 0, 'updated' => 0, 'skipped' => $skipped];
        }

        // Rows can be found by request ID or by pull key; keep both maps current as rows
        // are created, renamed and merged within the batch.
        $byCppmId = $this->logRepo->findByCppmSessionIds($server, array_values(array_unique(array_column($relevant, 'cppmId'))));
        $byKey    = $this->logRepo->findBySessionIds($server, array_values(array_unique(array_merge(
            array_column($relevant, 'cppmId'),
            array_filter(array_column($relevant, 'pullKey')),
        ))));
        $ifaceMap = $this->ifaceRepo->findByMacs(array_values(array_unique(array_column($relevant, 'mac'))));

        foreach ($relevant as ['event' => $event, 'cppmId' => $cppmId, 'mac' => $mac, 'pullKey' => $pullKey]) {
            $byRequest = $byCppmId[$cppmId] ?? $byKey[$cppmId] ?? null;
            $byPull    = $pullKey !== null ? ($byKey[$pullKey] ?? null) : null;

            if ($byRequest !== null && $byPull !== null && $byRequest !== $byPull) {
                // The pull stored this session under its key and netevents stored it under
                // the request ID: keep the pulled row and fold the netevents details into it.
                $this->mergeInto($byPull, $byRequest);
                unset($byKey[$byRequest->getSessionId()]);
                $this->em->remove($byRequest);
                $log = $byPull;
            } else {
                $log = $byRequest ?? $byPull;
            }

            if ($log === null) {
                $log = new ClearpassAuthLog($pullKey ?? $cppmId, $mac, self::sessionStart($event));
                $log->setClearpassServer($server);
                $this->em->persist($log);
                $created++;
            } else {
                $updated++;
            }

            if ($pullKey !== null && $log->getSessionId() !== $pullKey) {
                unset($byKey[$log->getSessionId()]);
                $log->setSessionId($pullKey);
            }
            $log->setCppmSessionId($cppmId);
            $byCppmId[$cppmId]            = $log;
            $byKey[$log->getSessionId()] = $log;

            $event['type'] === self::TYPE_AUTH
                ? $this->applyAuth($log, $event['data'])
                : $this->applyAccounting($log, $event['data']);

            $iface = $ifaceMap[$mac] ?? null;
            if ($iface !== null) {
                $log->setNetworkInterface($log->getNetworkInterface() ?? $iface);
                $this->updateInterface($iface, $log);
            }
        }

        return ['created' => $created, 'updated' => $updated, 'skipped' => $skipped];
    }

    /**
     * Records the log as the interface's most recent authentication if it is newer than
     * what the interface has, and logs the switch port it was seen on. Does not flush.
     */
    public function updateInterface(NetworkInterface $iface, ClearpassAuthLog $log): void
    {
        $authTs = $log->getAuthTimestamp();
        if ($iface->getLastAuthAt() !== null && $authTs <= $iface->getLastAuthAt()) {
            return;
        }

        $iface->setLastAuthAt($authTs);
        $iface->setSwitchIp($log->getNasIp());
        $iface->setSwitchPort($log->getNasPortId());

        if ($log->getNasIp() !== null && $log->getNasPortId() !== null) {
            $this->em->persist(new SwitchPortLog($iface, SwitchPortLogSource::ClearPass, $log->getNasIp(), $log->getNasPortId(), $authTs));
        }
    }

    /** Returns the MAC as lowercase colon-separated hex, or '' if it isn't 12 hex digits. */
    public static function normaliseMac(string $mac): string
    {
        $hex = preg_replace('/[^0-9a-fA-F]/', '', $mac);
        if (strlen($hex) !== 12) {
            return '';
        }
        return implode(':', str_split(strtolower($hex), 2));
    }

    private function applyAuth(ClearpassAuthLog $log, array $d): void
    {
        $log->setUsername(self::str($d['username'] ?? null, 255) ?? $log->getUsername());
        $log->setService(self::str($d['service'] ?? null, 255) ?? $log->getService());
        $log->setAuthProtocol(self::str($d['auth_method'] ?? null, 100) ?? $log->getAuthProtocol());
        $log->setNasIp(self::str($d['nad_ip'] ?? null, 45) ?? $log->getNasIp());
        $log->setNasPortId(self::str($d['nas_port_id'] ?? null, 255) ?? $log->getNasPortId());
        $log->setRole(self::list($d['roles'] ?? null) ?? $log->getRole());
        $log->setEnforcementProfile(self::list($d['enfprofiles'] ?? null) ?? $log->getEnforcementProfile());
    }

    private function applyAccounting(ClearpassAuthLog $log, array $d): void
    {
        $log->setIpAddress(self::str($d['framed_ip'] ?? null, 45) ?? $log->getIpAddress());
        $log->setNasIp(self::str($d['nad_ip'] ?? null, 45) ?? $log->getNasIp());
        $log->setVlan(self::str($d['aruba_user_vlan'] ?? null, 50) ?? $log->getVlan());
        // The auth event's role list is more complete; only fall back to the Aruba role.
        $log->setRole($log->getRole() ?? self::str($d['aruba_user_role'] ?? null, 255));
        $log->setUsername($log->getUsername() ?? self::str($d['username'] ?? null, 255));

        // Wireless accounting reports NAS-Port-Id "0", which isn't a real port.
        if (($d['nas_port_type'] ?? '') !== 'Wireless-802.11') {
            $log->setNasPortId(self::str($d['nas_port_id'] ?? null, 255) ?? $log->getNasPortId());
        }
    }

    /**
     * The Insight session API's ID for this session: `<Acct-Session-Id>|<mac as bare hex>`.
     * Only accounting events carry the Acct-Session-Id.
     */
    private static function pullKey(array $event, string $mac): ?string
    {
        if ($event['type'] !== self::TYPE_RADIUS_ACCT) {
            return null;
        }
        $acctId = trim((string) ($event['data']['acct_id'] ?? ''));
        return $acctId === '' ? null : $acctId . '|' . str_replace(':', '', $mac);
    }

    /** Copies fields $target is missing from $source, and keeps the earlier start time. */
    private function mergeInto(ClearpassAuthLog $target, ClearpassAuthLog $source): void
    {
        $target->setIpAddress($target->getIpAddress() ?? $source->getIpAddress());
        $target->setUsername($target->getUsername() ?? $source->getUsername());
        $target->setService($source->getService() ?? $target->getService());
        // The pull stores NAS-Port-Type here; netevents has the real auth method.
        $target->setAuthProtocol($source->getAuthProtocol() ?? $target->getAuthProtocol());
        $target->setNasIp($target->getNasIp() ?? $source->getNasIp());
        $target->setNasPortId($target->getNasPortId() ?? $source->getNasPortId());
        $target->setRole($source->getRole() ?? $target->getRole());
        $target->setEnforcementProfile($target->getEnforcementProfile() ?? $source->getEnforcementProfile());
        $target->setVlan($target->getVlan() ?? $source->getVlan());
        $target->setNetworkInterface($target->getNetworkInterface() ?? $source->getNetworkInterface());
        if ($source->getAuthTimestamp() < $target->getAuthTimestamp()) {
            $target->setAuthTimestamp($source->getAuthTimestamp());
        }
    }

    private static function eventMac(array $event): string
    {
        $d = $event['data'];
        return (string) ($event['type'] === self::TYPE_RADIUS_ACCT
            ? ($d['calling_station_id'] ?? '')
            : ($d['mac'] ?? ''));
    }

    /**
     * Auth events carry their own timestamp. Accounting interim updates usually lack
     * start_time, so derive it from the event time minus the session duration.
     */
    private static function sessionStart(array $event): \DateTimeImmutable
    {
        $d  = $event['data'];
        $ts = $event['timestamp'];

        if ($event['type'] === self::TYPE_AUTH && !empty($d['timestamp'])) {
            $ts = (int) $d['timestamp'];
        } elseif ($event['type'] === self::TYPE_RADIUS_ACCT) {
            if (!empty($d['start_time'])) {
                $ts = (int) $d['start_time'];
            } elseif (!empty($d['duration'])) {
                $ts -= (int) $d['duration'];
            }
        }

        return (new \DateTimeImmutable())->setTimestamp($ts);
    }

    /** Non-empty string truncated to $max characters, or null. */
    private static function str(mixed $value, int $max): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);
        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /** Comma-joined non-empty list values, or null if the list is empty. */
    private static function list(mixed $value): ?string
    {
        if (!is_array($value)) {
            return null;
        }
        $items = array_filter(array_map(fn($v) => is_scalar($v) ? trim((string) $v) : '', $value), fn($v) => $v !== '');
        return $items === [] ? null : mb_substr(implode(', ', $items), 0, 255);
    }
}
