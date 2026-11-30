<?php

namespace App\Tests\Unit\MessageHandler;

use App\Message\PushDnsMessage;
use App\MessageHandler\PushDnsMessageHandler;
use App\Repository\DnsServerRepository;
use App\Service\DnsDeployService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

class PushDnsMessageHandlerTest extends TestCase
{
    public function testHoldsThePerServerRunLockWhilePushing(): void
    {
        // Two workers consume the push queue; a second push for the same
        // server must wait for the first rather than run alongside it.
        $locks = new LockFactory(new InMemoryStore());

        $heldDuringPush = null;
        $repo = $this->createMock(DnsServerRepository::class);
        $repo->expects($this->once())
            ->method('find')
            ->with(7)
            ->willReturnCallback(function () use ($locks, &$heldDuringPush) {
                $other = $locks->createLock('push_dns_7_run');
                $heldDuringPush = !$other->acquire();
                return null; // server gone: the handler stops here
            });

        $handler = new PushDnsMessageHandler(
            $repo,
            $this->createStub(DnsDeployService::class),
            $this->createStub(EntityManagerInterface::class),
            $locks,
        );
        $handler(new PushDnsMessage(7));

        $this->assertTrue($heldDuringPush, 'run lock not held during the push');
        $this->assertTrue($locks->createLock('push_dns_7_run')->acquire(), 'run lock not released afterwards');
    }
}
