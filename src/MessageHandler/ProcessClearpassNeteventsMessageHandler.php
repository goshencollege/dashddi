<?php

namespace App\MessageHandler;

use App\Entity\ClearpassServer;
use App\Message\ProcessClearpassNeteventsMessage;
use App\Service\ClearpassNeteventParser;
use App\Service\ClearpassSessionRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class ProcessClearpassNeteventsMessageHandler
{
    public function __construct(
        private readonly EntityManagerInterface   $em,
        private readonly ClearpassNeteventParser  $parser,
        private readonly ClearpassSessionRecorder $recorder,
        private readonly LoggerInterface          $logger,
    ) {}

    public function __invoke(ProcessClearpassNeteventsMessage $message): void
    {
        $server = $this->em->find(ClearpassServer::class, $message->clearpassServerId);
        if ($server === null) {
            // Server was deleted after the batch was queued; nothing to attach it to.
            return;
        }

        $parsed = $this->parser->parse((string) base64_decode($message->payloadBase64));
        if ($parsed['malformed'] > 0) {
            $this->logger->warning('Skipped {count} malformed ClearPass netevents lines in {file}', [
                'count' => $parsed['malformed'],
                'file'  => $message->filename ?? '(unnamed batch)',
            ]);
        }

        // A unique-constraint violation here means another worker created one of these
        // sessions concurrently. Letting it throw makes Messenger retry the batch, and the
        // retry updates the now-existing row instead of inserting it.
        $this->recorder->ingestNetevents($server, $parsed['events']);
        $this->em->flush();
    }
}
