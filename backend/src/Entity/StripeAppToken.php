<?php

namespace App\Entity;

use App\Doctrine\Type\UuidType;
use App\Repository\StripeAppTokenRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: StripeAppTokenRepository::class)]
#[ORM\Index(name: 'idx_stripe_app_token_account', columns: ['stripe_account_id'])]
class StripeAppToken
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private ?Uuid $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?User $user = null;

    #[ORM\Column(length: 255)]
    private string $stripeAccountId;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Company $company;

    #[ORM\Column(options: ['default' => false])]
    private bool $autoMode = false;

    /** Stripe metadata key whose value picks the invoice series, for example "app". */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $seriesMetadataKey = null;

    /**
     * Metadata value (lower case) to document series id.
     *
     * @var array<string, string>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $seriesMap = null;

    #[ORM\Column(length: 512)]
    private string $accessToken;

    #[ORM\Column(length: 512)]
    private string $refreshToken;

    #[ORM\Column]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    public function __construct()
    {
        $this->id = Uuid::v7();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getStripeAccountId(): string
    {
        return $this->stripeAccountId;
    }

    public function setStripeAccountId(string $stripeAccountId): static
    {
        $this->stripeAccountId = $stripeAccountId;

        return $this;
    }

    public function getCompany(): Company
    {
        return $this->company;
    }

    public function setCompany(Company $company): static
    {
        $this->company = $company;

        return $this;
    }

    public function isAutoMode(): bool
    {
        return $this->autoMode;
    }

    public function setAutoMode(bool $autoMode): static
    {
        $this->autoMode = $autoMode;

        return $this;
    }

    public function getSeriesMetadataKey(): ?string
    {
        return $this->seriesMetadataKey;
    }

    public function setSeriesMetadataKey(?string $seriesMetadataKey): static
    {
        $this->seriesMetadataKey = $seriesMetadataKey;

        return $this;
    }

    /** @return array<string, string> */
    public function getSeriesMap(): array
    {
        return $this->seriesMap ?? [];
    }

    /** @param array<string, string> $seriesMap */
    public function setSeriesMap(array $seriesMap): static
    {
        $this->seriesMap = $seriesMap === [] ? null : $seriesMap;

        return $this;
    }

    public function getAccessToken(): string
    {
        return $this->accessToken;
    }

    public function setAccessToken(string $accessToken): static
    {
        $this->accessToken = $accessToken;

        return $this;
    }

    public function getRefreshToken(): string
    {
        return $this->refreshToken;
    }

    public function setRefreshToken(string $refreshToken): static
    {
        $this->refreshToken = $refreshToken;

        return $this;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function setExpiresAt(\DateTimeImmutable $expiresAt): static
    {
        $this->expiresAt = $expiresAt;

        return $this;
    }

    public function isExpired(): bool
    {
        return $this->expiresAt < new \DateTimeImmutable();
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(?\DateTimeImmutable $updatedAt): static
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }
}
