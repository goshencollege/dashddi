<?php

namespace App\Entity;

use App\Entity\Trait\AuditableTrait;
use App\Repository\ClearpassServerRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: ClearpassServerRepository::class)]
#[ORM\Table(name: 'clearpass_server')]
class ClearpassServer
{
    use AuditableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    private string $name = '';

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    #[Assert\Url(protocols: ['https'], message: 'The API URL must use HTTPS.')]
    private string $apiUrl = '';

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    private string $clientId = '';

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $clientSecret = null;

    #[ORM\Column]
    private bool $verifyTls = true;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastAuthLogPull = null;

    /** Save raw netevents requests to clearpass_netevent_capture for troubleshooting. */
    #[ORM\Column(options: ['default' => false])]
    private bool $captureNetevents = false;

    /** When the last netevents batch (including heartbeats) arrived for this server. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastNeteventAt = null;

    public function getId(): ?int { return $this->id; }

    public function getName(): string { return $this->name; }
    public function setName(string $name): static { $this->name = $name; return $this; }

    public function getApiUrl(): string { return $this->apiUrl; }
    public function setApiUrl(string $apiUrl): static { $this->apiUrl = rtrim($apiUrl, '/'); return $this; }

    public function getClientId(): string { return $this->clientId; }
    public function setClientId(string $clientId): static { $this->clientId = $clientId; return $this; }

    public function getClientSecret(): ?string { return $this->clientSecret; }
    public function setClientSecret(?string $clientSecret): static { $this->clientSecret = $clientSecret; return $this; }

    public function isVerifyTls(): bool { return $this->verifyTls; }
    public function setVerifyTls(bool $verifyTls): static { $this->verifyTls = $verifyTls; return $this; }

    public function getDescription(): ?string { return $this->description; }
    public function setDescription(?string $description): static { $this->description = $description; return $this; }

    public function getLastAuthLogPull(): ?\DateTimeImmutable { return $this->lastAuthLogPull; }
    public function setLastAuthLogPull(?\DateTimeImmutable $dt): static { $this->lastAuthLogPull = $dt; return $this; }

    public function isCaptureNetevents(): bool { return $this->captureNetevents; }
    public function setCaptureNetevents(bool $capture): static { $this->captureNetevents = $capture; return $this; }

    public function getLastNeteventAt(): ?\DateTimeImmutable { return $this->lastNeteventAt; }
    public function setLastNeteventAt(?\DateTimeImmutable $dt): static { $this->lastNeteventAt = $dt; return $this; }
}
