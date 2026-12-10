<?php

namespace App\Controller\Api;

use App\Entity\ClearpassNeteventCapture;
use App\Entity\ClearpassServer;
use App\Message\ProcessClearpassNeteventsMessage;
use App\Repository\ClearpassNeteventCaptureRepository;
use App\Repository\ClearpassServerRepository;
use App\Service\ClearpassNeteventParser;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Receives ClearPass netevents (Insight → Netevents Targets). Each POST is a gzip batch
 * of `<timestamp>,<type>,<json>` lines; it is validated here and processed on the
 * async_priority queue so ClearPass gets a fast response.
 *
 * ClearPass authenticates with HTTP Basic: any username, and an API token
 * (allowed on api_clearpass_netevents_capture) as the password.
 */
#[Route('/api/clearpass')]
class ClearpassNeteventApiController extends AbstractController
{
    /** Captured bodies larger than this are truncated before storage. */
    public const MAX_BODY_BYTES = 4 * 1024 * 1024;

    /** Only the newest captures are kept. */
    public const MAX_CAPTURES = 1000;

    private const REDACTED_HEADERS = ['authorization', 'cookie', 'php-auth-user', 'php-auth-pw'];

    public function __construct(
        private readonly EntityManagerInterface             $em,
        private readonly ClearpassNeteventCaptureRepository $captureRepo,
        private readonly ClearpassServerRepository          $serverRepo,
        private readonly ClearpassNeteventParser            $parser,
        private readonly MessageBusInterface                $bus,
    ) {}

    #[Route('/netevents', name: 'api_clearpass_netevents_capture', methods: ['GET', 'POST', 'PUT'])]
    public function receive(Request $request): JsonResponse
    {
        $server = $this->resolveServer($request);
        if ($server instanceof JsonResponse) {
            return $server;
        }

        $raw = $request->getContent();

        if ($server->isCaptureNetevents()) {
            $this->capture($request, $raw);
        }

        $server->setLastNeteventAt(new \DateTimeImmutable());
        $this->em->flush();

        if ($raw === '') {
            return $this->json(['status' => 'ok', 'queued' => false]);
        }

        try {
            $text = $this->parser->decode($raw);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        $this->bus->dispatch(new ProcessClearpassNeteventsMessage(
            $server->getId(),
            base64_encode($text),
            $request->headers->get('X-Netevents-Filename'),
        ));

        return $this->json(['status' => 'ok', 'queued' => true]);
    }

    /**
     * Uses ?server=<id> when given, otherwise the only configured ClearPass server.
     * Errors make ClearPass keep the batch and retry, so nothing is lost while the
     * configuration is fixed.
     */
    private function resolveServer(Request $request): ClearpassServer|JsonResponse
    {
        $id = $request->query->get('server');
        if ($id !== null) {
            $server = ctype_digit((string) $id) ? $this->serverRepo->find((int) $id) : null;
            return $server ?? $this->json(['error' => 'Unknown ClearPass server ID ' . $id], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $servers = $this->serverRepo->findBy([], ['id' => 'ASC'], 2);
        return match (count($servers)) {
            0       => $this->json(['error' => 'No ClearPass server is configured in DashDDI'], Response::HTTP_UNPROCESSABLE_ENTITY),
            1       => $servers[0],
            default => $this->json(['error' => 'Several ClearPass servers are configured; add ?server=<id> to the target URL'], Response::HTTP_UNPROCESSABLE_ENTITY),
        };
    }

    private function capture(Request $request, string $raw): void
    {
        $size      = strlen($raw);
        $truncated = $size > self::MAX_BODY_BYTES;
        if ($truncated) {
            $raw = substr($raw, 0, self::MAX_BODY_BYTES);
        }

        // Store text as-is; anything that isn't valid UTF-8 (gzip, binary) goes in as base64.
        if (mb_check_encoding($raw, 'UTF-8')) {
            $body     = $raw;
            $encoding = ClearpassNeteventCapture::ENCODING_RAW;
        } else {
            $body     = base64_encode($raw);
            $encoding = ClearpassNeteventCapture::ENCODING_BASE64;
        }

        $headers = $request->headers->all();
        foreach (self::REDACTED_HEADERS as $name) {
            if (isset($headers[$name])) {
                $headers[$name] = ['[redacted]'];
            }
        }

        $this->em->persist((new ClearpassNeteventCapture($request->getMethod(), $request->getRequestUri(), $body, $encoding, $size))
            ->setClientIp($request->getClientIp())
            ->setContentType($request->headers->get('Content-Type'))
            ->setHeaders($headers)
            ->setTruncated($truncated));
        $this->em->flush();

        $this->captureRepo->pruneToNewest(self::MAX_CAPTURES);
    }
}
