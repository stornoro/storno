<?php

declare(strict_types=1);

namespace App\Entity;

use App\Doctrine\Type\UuidType;
use App\Repository\RemoteSigningAgentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * A signing agent on a user's computer that accepts sign requests from the same
 * user's other devices. It is the agent of one person: only its owner may send
 * it requests, since it signs with that person's certificate.
 */
#[ORM\Entity(repositoryClass: RemoteSigningAgentRepository::class)]
#[ORM\Table(name: 'remote_signing_agent')]
#[ORM\Index(name: 'idx_rsa_user', columns: ['user_id', 'revoked_at'])]
class RemoteSigningAgent
{
    /** The only scope of the API key an agent uses. It opens the agent endpoints and nothing else. */
    public const TOKEN_SCOPE = 'remote_signing.agent';

    /** An agent that has not called in for this long is shown as offline. */
    public const ONLINE_WINDOW_SECONDS = 20;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private ?Uuid $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne(targetEntity: Organization::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Organization $organization;

    /** The API key this agent authenticates with. Requests with any other key are refused. */
    #[ORM\ManyToOne(targetEntity: ApiToken::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ApiToken $apiToken = null;

    #[ORM\Column(length: 120)]
    private string $name = '';

    #[ORM\Column(length: 20)]
    private string $platform = '';

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $version = null;

    /** Curve25519 public key, base64. Clients seal the PIN to it. */
    #[ORM\Column(length: 64)]
    private string $publicKey = '';

    /** The agent locked itself after wrong PINs; it is unlocked only at the computer. */
    #[ORM\Column]
    private bool $locked = false;

    #[ORM\Column]
    private bool $tokenPresent = false;

    /** Certificates the agent offers: id, subject, issuer, notAfter, kind. */
    #[ORM\Column(type: Types::JSON)]
    private array $certificates = [];

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastSeenAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    public function __construct(User $user, Organization $organization)
    {
        $this->id = Uuid::v7();
        $this->user = $user;
        $this->organization = $organization;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?Uuid { return $this->id; }
    public function getUser(): User { return $this->user; }
    public function getOrganization(): Organization { return $this->organization; }
    public function getApiToken(): ?ApiToken { return $this->apiToken; }
    public function setApiToken(?ApiToken $apiToken): static { $this->apiToken = $apiToken; return $this; }
    public function getName(): string { return $this->name; }
    public function setName(string $name): static { $this->name = mb_substr($name, 0, 120); return $this; }
    public function getPlatform(): string { return $this->platform; }
    public function setPlatform(string $platform): static { $this->platform = mb_substr($platform, 0, 20); return $this; }
    public function getVersion(): ?string { return $this->version; }
    public function setVersion(?string $version): static { $this->version = $version === null ? null : mb_substr($version, 0, 20); return $this; }
    public function getPublicKey(): string { return $this->publicKey; }
    public function setPublicKey(string $publicKey): static { $this->publicKey = $publicKey; return $this; }
    public function isLocked(): bool { return $this->locked; }
    public function setLocked(bool $locked): static { $this->locked = $locked; return $this; }
    public function isTokenPresent(): bool { return $this->tokenPresent; }
    public function setTokenPresent(bool $tokenPresent): static { $this->tokenPresent = $tokenPresent; return $this; }
    public function getCertificates(): array { return $this->certificates; }
    public function setCertificates(array $certificates): static { $this->certificates = $certificates; return $this; }
    public function getLastSeenAt(): ?\DateTimeImmutable { return $this->lastSeenAt; }
    public function setLastSeenAt(?\DateTimeImmutable $lastSeenAt): static { $this->lastSeenAt = $lastSeenAt; return $this; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getRevokedAt(): ?\DateTimeImmutable { return $this->revokedAt; }
    public function setRevokedAt(?\DateTimeImmutable $revokedAt): static { $this->revokedAt = $revokedAt; return $this; }

    public function isOnline(?\DateTimeImmutable $now = null): bool
    {
        if ($this->revokedAt !== null || $this->lastSeenAt === null) {
            return false;
        }

        return ($now ?? new \DateTimeImmutable())->getTimestamp() - $this->lastSeenAt->getTimestamp() <= self::ONLINE_WINDOW_SECONDS;
    }

    public function offersCertificate(string $certificateId): bool
    {
        foreach ($this->certificates as $certificate) {
            if (strcasecmp((string) ($certificate['id'] ?? ''), $certificateId) === 0) {
                return true;
            }
        }

        return false;
    }

    /** What the owner's devices see. */
    public function toArray(): array
    {
        return [
            'id' => $this->id?->toRfc4122(),
            'name' => $this->name,
            'platform' => $this->platform,
            'version' => $this->version,
            'publicKey' => $this->publicKey,
            'online' => $this->isOnline(),
            'locked' => $this->locked,
            'tokenPresent' => $this->tokenPresent,
            'certificates' => $this->certificates,
            'lastSeenAt' => $this->lastSeenAt?->format(\DATE_ATOM),
            'createdAt' => $this->createdAt->format(\DATE_ATOM),
        ];
    }
}
