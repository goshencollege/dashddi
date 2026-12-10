<?php

namespace App\Entity;

use App\Repository\ClearpassNeteventCaptureRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Raw copy of an HTTP request ClearPass sent to the netevents capture endpoint.
 * Used to learn the netevents payload format before writing a real parser.
 */
#[ORM\Entity(repositoryClass: ClearpassNeteventCaptureRepository::class)]
#[ORM\Table(name: 'clearpass_netevent_capture')]
#[ORM\Index(columns: ['received_at'], name: 'idx_clearpass_netevent_capture_received')]
class ClearpassNeteventCapture
{
    public const ENCODING_RAW    = 'raw';
    public const ENCODING_BASE64 = 'base64';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private \DateTimeImmutable $receivedAt;

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $clientIp = null;

    #[ORM\Column(length: 10)]
    private string $method;

    #[ORM\Column(length: 2048)]
    private string $uri;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $contentType = null;

    /** @var array<string, string[]> */
    #[ORM\Column(type: Types::JSON)]
    private array $headers = [];

    /** Body as received (UTF-8 text), or base64 if it isn't valid UTF-8 (e.g. gzip). */
    #[ORM\Column(type: Types::TEXT, length: 4294967295)]
    private string $body;

    #[ORM\Column(length: 10)]
    private string $bodyEncoding;

    /** Size of the original body in bytes, before any truncation. */
    #[ORM\Column]
    private int $bodySize;

    #[ORM\Column]
    private bool $truncated = false;

    public function __construct(string $method, string $uri, string $body, string $bodyEncoding, int $bodySize)
    {
        $this->receivedAt   = new \DateTimeImmutable();
        $this->method       = $method;
        $this->uri          = $uri;
        $this->body         = $body;
        $this->bodyEncoding = $bodyEncoding;
        $this->bodySize     = $bodySize;
    }

    public function getId(): ?int { return $this->id; }

    public function getReceivedAt(): \DateTimeImmutable { return $this->receivedAt; }

    public function getClientIp(): ?string { return $this->clientIp; }
    public function setClientIp(?string $ip): static { $this->clientIp = $ip; return $this; }

    public function getMethod(): string { return $this->method; }

    public function getUri(): string { return $this->uri; }

    public function getContentType(): ?string { return $this->contentType; }
    public function setContentType(?string $type): static { $this->contentType = $type; return $this; }

    public function getHeaders(): array { return $this->headers; }
    public function setHeaders(array $headers): static { $this->headers = $headers; return $this; }

    public function getBody(): string { return $this->body; }

    public function getBodyEncoding(): string { return $this->bodyEncoding; }

    public function getBodySize(): int { return $this->bodySize; }

    public function isTruncated(): bool { return $this->truncated; }
    public function setTruncated(bool $truncated): static { $this->truncated = $truncated; return $this; }
}
