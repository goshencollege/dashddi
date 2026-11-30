<?php

namespace App\MessageHandler;

use App\Entity\PushLog;
use App\Message\PushDnsMessage;
use App\Messenger\PushDeduplication;
use App\Repository\DnsServerRepository;
use App\Service\DnsDeployService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class PushDnsMessageHandler
{
    public function __construct(
        private readonly DnsServerRepository $repo,
        private readonly DnsDeployService $deployer,
        private readonly EntityManagerInterface $em,
        private readonly LockFactory $locks,
    ) {}

    public function __invoke(PushDnsMessage $message): void
    {
        // One DNS server's pushes run one at a time, so an older push can't
        // finish after a newer one - see PushDeduplication. Waits for one
        // already running; the push then reads the database as it is after.
        $lock = $this->locks->createLock(PushDeduplication::runLockKey('push_dns_' . $message->serverId), PushDeduplication::RUN_LOCK_TTL);
        $lock->acquire(true);
        try {
            $this->push($message);
        } finally {
            $lock->release();
        }
    }

    private function push(PushDnsMessage $message): void
    {
        $server = $this->repo->find($message->serverId);
        if ($server === null) {
            return;
        }

        $startedAt = new \DateTimeImmutable();

        try {
            $result    = $this->deployer->deployToServer($server);
            $success   = $this->isSuccess($result);
            $error     = null;
        } catch (\Throwable $e) {
            $result  = [];
            $success = false;
            $error   = $e->getMessage();
        }

        $log = new PushLog('dns', $server->getName(), $success, $result, $startedAt, new \DateTimeImmutable(), $error);
        $this->em->clear();
        $this->em->persist($log);
        $this->em->flush();
    }

    private function isSuccess(array $result): bool
    {
        foreach ($result['views'] ?? [] as $viewResult) {
            if (isset($viewResult['mkdir']) && !$viewResult['mkdir']['success']) {
                return false;
            }
            foreach ($viewResult['zones'] ?? [] as $zone) {
                if (!$zone['success']) {
                    return false;
                }
            }
        }
        if (isset($result['conf']) && !$result['conf']['success']) {
            return false;
        }
        if (isset($result['reload']) && !$result['reload']['success']) {
            return false;
        }
        return true;
    }
}
