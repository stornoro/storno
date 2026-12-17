<?php

declare(strict_types=1);

namespace App\Entity;

use App\Doctrine\Type\UuidType;
use App\Repository\RemoteSignDocumentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/** One PDF of a remote sign request: the file to sign, then the signed copy. */
#[ORM\Entity(repositoryClass: RemoteSignDocumentRepository::class)]
#[ORM\Table(name: 'remote_sign_document')]
class RemoteSignDocument
{
    public const OUTCOME_SIGNED = 'signed';
    public const OUTCOME_FAILED = 'failed';
    public const OUTCOME_SKIPPED = 'skipped';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private ?Uuid $id = null;

    #[ORM\ManyToOne(targetEntity: RemoteSignRequest::class, inversedBy: 'documents')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private RemoteSignRequest $request;

    #[ORM\Column]
    private int $position = 0;

    #[ORM\Column(length: 255)]
    private string $name = '';

    /** SHA-256 of the file to sign, hex. The agent checks it against what the person confirmed. */
    #[ORM\Column(length: 64)]
    private string $sha256 = '';

    #[ORM\Column]
    private int $size = 0;

    /** Storage path of the file to sign. Null once it has been deleted. */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $inputPath = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $signedPath = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $signedSha256 = null;

    #[ORM\Column(nullable: true)]
    private ?int $signedSize = null;

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $outcome = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $message = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(RemoteSignRequest $request, int $position, string $name, string $sha256, int $size)
    {
        $this->id = Uuid::v7();
        $this->request = $request;
        $this->position = $position;
        $this->name = mb_substr($name, 0, 255);
        $this->sha256 = $sha256;
        $this->size = $size;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?Uuid { return $this->id; }
    public function getRequest(): RemoteSignRequest { return $this->request; }
    public function getPosition(): int { return $this->position; }
    public function getName(): string { return $this->name; }
    public function getSha256(): string { return $this->sha256; }
    public function getSize(): int { return $this->size; }
    public function getInputPath(): ?string { return $this->inputPath; }
    public function setInputPath(?string $inputPath): static { $this->inputPath = $inputPath; return $this; }
    public function getSignedPath(): ?string { return $this->signedPath; }
    public function getSignedSha256(): ?string { return $this->signedSha256; }
    public function getSignedSize(): ?int { return $this->signedSize; }
    public function getOutcome(): ?string { return $this->outcome; }
    public function getMessage(): ?string { return $this->message; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function setSigned(?string $path, ?string $sha256, ?int $size): static
    {
        $this->signedPath = $path;
        $this->signedSha256 = $sha256;
        $this->signedSize = $size;

        return $this;
    }

    public function setOutcome(?string $outcome, ?string $message = null): static
    {
        $this->outcome = $outcome;
        $this->message = $message === null ? null : mb_substr($message, 0, 500);

        return $this;
    }

    /** The name offered for the signed copy: "contract.pdf" becomes "contract-semnat.pdf". */
    public function getSignedName(): string
    {
        $base = preg_replace('/\.pdf$/i', '', $this->name) ?? $this->name;

        return $base . '-semnat.pdf';
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id?->toRfc4122(),
            'name' => $this->name,
            'sha256' => $this->sha256,
            'size' => $this->size,
            'outcome' => $this->outcome,
            'message' => $this->message,
            'signed' => $this->signedPath !== null,
            'signedName' => $this->signedPath !== null ? $this->getSignedName() : null,
            'signedSha256' => $this->signedSha256,
            'signedSize' => $this->signedSize,
        ];
    }
}
