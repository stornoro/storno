<?php

namespace App\Entity;

use App\Doctrine\Type\UuidType;
use App\Repository\EmailSuppressionRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * An address the platform sender no longer writes to: the mail server said the
 * mailbox does not exist. One row per address, for every company.
 */
#[ORM\Entity(repositoryClass: EmailSuppressionRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_email_suppression_email', columns: ['email'])]
#[ORM\Index(name: 'idx_email_suppression_created', columns: ['created_at'])]
class EmailSuppression
{
    public const REASON_HARD_BOUNCE = 'hard_bounce';
    public const REASON_MANUAL = 'manual';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    /** Lower case. */
    #[ORM\Column(length: 255)]
    private string $email;

    #[ORM\Column(length: 30)]
    private string $reason;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $detail = null;

    /** The email whose bounce put the address here. */
    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    private ?Uuid $emailLogId = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(string $email, string $reason)
    {
        $this->id = Uuid::v7();
        $this->email = mb_strtolower(trim($email));
        $this->reason = $reason;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function getDetail(): ?string
    {
        return $this->detail;
    }

    public function setDetail(?string $detail): static
    {
        $this->detail = $detail === null ? null : mb_substr($detail, 0, 500);

        return $this;
    }

    public function getEmailLogId(): ?Uuid
    {
        return $this->emailLogId;
    }

    public function setEmailLogId(?Uuid $emailLogId): static
    {
        $this->emailLogId = $emailLogId;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
