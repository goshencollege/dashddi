<?php

namespace App\MessageHandler;

use App\Entity\PushLog;
use App\Message\PushDhcpMessage;
use App\Messenger\PushDeduplication;
use App\Repository\DhcpServerRepository;
use App\Service\DhcpDeployService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class PushDhcpMessageHandler
{
    public function __construct(
        private readonly DhcpServerRepository $repo,
        private readonly DhcpDeployService $deployer,
        private readonly EntityManagerInterface $em,
        private readonly LockFactory $locks,
    ) {}

    public function __invoke(PushDhcpMessage $message): void
    {
        // DHCP pushes (one server or all) run one at a time - they share the
        // generated config - so an older push can't finish after a newer
        // one; see PushDeduplication. Waits for one already running; the
        // push then reads the database as it is after.
        $lock = $this->locks->createLock(PushDeduplication::runLockKey('push_dhcp'), PushDeduplication::RUN_LOCK_TTL);
        $lock->acquire(true);
        try {
            $this->push($message);
        } finally {
            $lock->release();
        }
    }

    private function push(PushDhcpMessage $message): void
    {
        $server = $this->repo->find($message->serverId);
        if ($server === null) {
            return;
        }

        $startedAt = new \DateTimeImmutable();

        try {
            $files   = $this->deployer->generateFiles(sys_get_temp_dir() . '/dhcp');
            $result  = $this->deployer->deployToServer($server, $files);
            $success = $this->isSuccess($result);
            $error   = null;
        } catch (\Throwable $e) {
            $result  = [];
            $success = false;
            $error   = $e->getMessage();
        }

        $log = new PushLog('dhcp', $server->getName(), $success, $result, $startedAt, new \DateTimeImmutable(), $error);
        $this->em->clear();
        $this->em->persist($log);
        $this->em->flush();
    }

    private function isSuccess(array $result): bool
    {
        foreach ($result as $svc) {
            if (!$svc['success']) {
                return false;
            }
            if (isset($svc['reload']) && $svc['reload'] !== null && !$svc['reload']['success']) {
                return false;
            }
        }
        return true;
    }
}
