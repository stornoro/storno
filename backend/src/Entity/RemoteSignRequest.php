<?php

declare(strict_types=1);

namespace App\Entity;

use App\Doctrine\Type\UuidType;
use App\Repository\RemoteSignRequestRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * One request to sign documents on the owner's computer. The PIN travels in
 * `sealed`, which only the agent can open; the backend relays it and forgets it
 * when the request ends.
 */
#[ORM\Entity(repositoryClass: RemoteSignRequestRepository::class)]
#[ORM\Table(name: 'remote_sign_request')]
#[ORM\Index(name: 'idx_rsr_agent_state', columns: ['agent_id', 'state', 'created_at'])]
#[ORM\Index(name: 'idx_rsr_user_created', columns: ['user_id', 'created_at'])]
#[ORM\Index(name: 'idx_rsr_state_expires', columns: ['state', 'expires_at'])]
class RemoteSignRequest
{
    public const STATE_PENDING = 'pending';
    public const STATE_CLAIMED = 'claimed';
    public const STATE_SIGNED = 'signed';
    public const STATE_FAILED = 'failed';
    public const STATE_EXPIRED = 'expired';
    public const STATE_CANCELLED = 'cancelled';

    public const OPEN_STATES = [self::STATE_PENDING, self::STATE_CLAIMED];

    /** How long a request may wait for the agent. */
    public const TTL_SECONDS = 180;
    /** A claimed request the agent never reported on is closed this long after its deadline. */
    public const CLAIM_GRACE_SECONDS = 120;

    public const MAX_DOCUMENTS = 10;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private ?Uuid $id = null;

    #[ORM\ManyToOne(targetEntity: RemoteSigningAgent::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private RemoteSigningAgent $agent;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Company $company = null;

    #[ORM\Column(length: 128)]
    private string $certificateId = '';

    /** The PIN envelope, base64. Null once the request has ended. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $sealed = null;

    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $placement = null;

    #[ORM\Column]
    private bool $visible = true;

    #[ORM\Column(length: 16)]
    private string $state = self::STATE_PENDING;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $failure = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $message = null;

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $clientIp = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $clientUserAgent = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $claimedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    /** @var Collection<int, RemoteSignDocument> */
    #[ORM\OneToMany(mappedBy: 'request', targetEntity: RemoteSignDocument::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $documents;

    public function __construct(Uuid $id, RemoteSigningAgent $agent, User $user)
    {
        $this->id = $id;
        $this->agent = $agent;
        $this->user = $user;
        $this->createdAt = new \DateTimeImmutable();
        $this->expiresAt = $this->createdAt->modify('+' . self::TTL_SECONDS . ' seconds');
        $this->documents = new ArrayCollection();
    }

    public function getId(): ?Uuid { return $this->id; }
    public function getAgent(): RemoteSigningAgent { return $this->agent; }
    public function getUser(): User { return $this->user; }
    public function getCompany(): ?Company { return $this->company; }
    public function setCompany(?Company $company): static { $this->company = $company; return $this; }
    public function getCertificateId(): string { return $this->certificateId; }
    public function setCertificateId(string $certificateId): static { $this->certificateId = $certificateId; return $this; }
    public function getSealed(): ?string { return $this->sealed; }
    public function setSealed(?string $sealed): static { $this->sealed = $sealed; return $this; }
    public function getPlacement(): ?array { return $this->placement; }
    public function setPlacement(?array $placement): static { $this->placement = $placement; return $this; }
    public function isVisible(): bool { return $this->visible; }
    public function setVisible(bool $visible): static { $this->visible = $visible; return $this; }
    public function getState(): string { return $this->state; }
    public function getFailure(): ?string { return $this->failure; }
    public function getMessage(): ?string { return $this->message; }
    public function getClientIp(): ?string { return $this->clientIp; }
    public function setClientIp(?string $clientIp): static { $this->clientIp = $clientIp; return $this; }
    public function getClientUserAgent(): ?string { return $this->clientUserAgent; }
    public function setClientUserAgent(?string $ua): static { $this->clientUserAgent = $ua === null ? null : mb_substr($ua, 0, 500); return $this; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getExpiresAt(): \DateTimeImmutable { return $this->expiresAt; }
    public function getClaimedAt(): ?\DateTimeImmutable { return $this->claimedAt; }
    public function getFinishedAt(): ?\DateTimeImmutable { return $this->finishedAt; }

    /** @return Collection<int, RemoteSignDocument> */
    public function getDocuments(): Collection { return $this->documents; }

    public function addDocument(RemoteSignDocument $document): static
    {
        $this->documents->add($document);

        return $this;
    }

    public function findDocument(string $id): ?RemoteSignDocument
    {
        foreach ($this->documents as $document) {
            if ($document->getId()?->toRfc4122() === $id) {
                return $document;
            }
        }

        return null;
    }

    public function isOpen(): bool
    {
        return \in_array($this->state, self::OPEN_STATES, true);
    }

    public function isPastDeadline(?\DateTimeImmutable $now = null): bool
    {
        return ($now ?? new \DateTimeImmutable()) > $this->expiresAt;
    }

    /** Past the deadline and the grace given to an agent that is still signing: nothing more is accepted. */
    public function isPastGrace(?\DateTimeImmutable $now = null): bool
    {
        return ($now ?? new \DateTimeImmutable())->getTimestamp() - $this->expiresAt->getTimestamp() > self::CLAIM_GRACE_SECONDS;
    }

    public function markClaimed(): static
    {
        $this->state = self::STATE_CLAIMED;
        $this->claimedAt = new \DateTimeImmutable();

        return $this;
    }

    /** End the request. The PIN envelope is dropped here, whatever the outcome. */
    public function finish(string $state, ?string $failure = null, ?string $message = null): static
    {
        $this->state = $state;
        $this->failure = $failure === null ? null : mb_substr($failure, 0, 32);
        $this->message = $message === null ? null : mb_substr($message, 0, 500);
        $this->finishedAt = new \DateTimeImmutable();
        $this->sealed = null;

        return $this;
    }

    /** What the owner's devices see. Never the envelope. */
    public function toArray(): array
    {
        return [
            'id' => $this->id?->toRfc4122(),
            'agentId' => $this->agent->getId()?->toRfc4122(),
            'state' => $this->state,
            'failure' => $this->failure,
            'message' => $this->message,
            'certificateId' => $this->certificateId,
            'createdAt' => $this->createdAt->format(\DATE_ATOM),
            'expiresAt' => $this->expiresAt->format(\DATE_ATOM),
            'claimedAt' => $this->claimedAt?->format(\DATE_ATOM),
            'finishedAt' => $this->finishedAt?->format(\DATE_ATOM),
            'documents' => array_map(static fn (RemoteSignDocument $d) => $d->toArray(), $this->documents->toArray()),
        ];
    }
}
