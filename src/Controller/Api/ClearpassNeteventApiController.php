<?php

namespace App\Controller\Api;

use App\Entity\ClearpassNeteventCapture;
use App\Repository\ClearpassNeteventCaptureRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Receives ClearPass netevents (Insight → Netevents Targets) and stores each request
 * verbatim so the payload format can be inspected. No parsing happens yet.
 *
 * ClearPass authenticates with HTTP Basic: any username, and an API token
 * (allowed on api_clearpass_netevents_capture) as the password.
 */
#[Route('/api/clearpass')]
class ClearpassNeteventApiController extends AbstractController
{
    /** Bodies larger than this are truncated before storage. */
    public const MAX_BODY_BYTES = 4 * 1024 * 1024;

    /** Only the newest captures are kept. */
    public const MAX_CAPTURES = 1000;

    private const REDACTED_HEADERS = ['authorization', 'cookie', 'php-auth-user', 'php-auth-pw'];

    public function __construct(
        private readonly EntityManagerInterface             $em,
        private readonly ClearpassNeteventCaptureRepository $repo,
    ) {}

    #[Route('/netevents', name: 'api_clearpass_netevents_capture', methods: ['GET', 'POST', 'PUT'])]
    public function capture(Request $request): JsonResponse
    {
        $raw  = $request->getContent();
        $size = strlen($raw);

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

        $capture = (new ClearpassNeteventCapture($request->getMethod(), $request->getRequestUri(), $body, $encoding, $size))
            ->setClientIp($request->getClientIp())
            ->setContentType($request->headers->get('Content-Type'))
            ->setHeaders($headers)
            ->setTruncated($truncated);

        $this->em->persist($capture);
        $this->em->flush();

        $this->repo->pruneToNewest(self::MAX_CAPTURES);

        return $this->json(['status' => 'ok', 'id' => $capture->getId()]);
    }
}
