<?php

declare(strict_types=1);

namespace App\Entity;

use App\Doctrine\Type\UuidType;
use App\Repository\ProductAliasRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * One exact invoice line text (with its unit) that belongs to a product. A product can carry
 * several texts; the product page lists them and the user can split one off into its own
 * product, after which the alias is locked to that product.
 *
 * `origin` says who attached the text to the product: `rule` (a matcher), `manual` (the user,
 * by a split) or `ai` (a reviewing process). `matchKey` is whatever key the matcher in use
 * stores for the text; it can be null.
 */
#[ORM\Entity(repositoryClass: ProductAliasRepository::class)]
#[ORM\Table(name: 'product_alias')]
#[ORM\UniqueConstraint(name: 'uniq_product_alias_name', columns: ['company_id', 'name', 'unit_of_measure'])]
#[ORM\Index(name: 'idx_product_alias_key', columns: ['company_id', 'unit_of_measure', 'match_key'])]
class ProductAlias
{
    public const ORIGIN_RULE = 'rule';
    public const ORIGIN_MANUAL = 'manual';
    public const ORIGIN_AI = 'ai';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Product $product;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    // Binary collation: two texts that differ only in case or accents are two aliases.
    #[ORM\Column(length: 255, options: ['collation' => 'utf8mb4_bin'])]
    private string $name;

    #[ORM\Column(length: 20)]
    private string $unitOfMeasure;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $matchKey = null;

    #[ORM\Column]
    private \DateTimeImmutable $firstSeenAt;

    #[ORM\Column]
    private \DateTimeImmutable $lastSeenAt;

    #[ORM\Column(length: 10)]
    private string $origin = self::ORIGIN_RULE;

    #[ORM\Column]
    private bool $locked = false;

    public function __construct(Company $company, Product $product, string $name, string $unitOfMeasure, ?string $matchKey = null, string $origin = self::ORIGIN_RULE)
    {
        $this->id = Uuid::v7();
        $this->company = $company;
        $this->product = $product;
        $this->name = mb_substr(trim($name), 0, 255);
        $this->unitOfMeasure = mb_substr($unitOfMeasure, 0, 20);
        $this->matchKey = $matchKey !== null ? mb_substr($matchKey, 0, 255) : null;
        $this->origin = $origin;
        $this->firstSeenAt = new \DateTimeImmutable();
        $this->lastSeenAt = $this->firstSeenAt;
    }

    public function getId(): Uuid { return $this->id; }
    public function getProduct(): Product { return $this->product; }
    public function setProduct(Product $product): static { $this->product = $product; return $this; }
    public function getCompany(): Company { return $this->company; }
    public function getName(): string { return $this->name; }
    public function getUnitOfMeasure(): string { return $this->unitOfMeasure; }
    public function getMatchKey(): ?string { return $this->matchKey; }
    public function setMatchKey(?string $matchKey): static { $this->matchKey = $matchKey !== null ? mb_substr($matchKey, 0, 255) : null; return $this; }
    public function getFirstSeenAt(): \DateTimeImmutable { return $this->firstSeenAt; }
    public function getLastSeenAt(): \DateTimeImmutable { return $this->lastSeenAt; }
    public function getOrigin(): string { return $this->origin; }
    public function setOrigin(string $origin): static { $this->origin = $origin; return $this; }
    public function isLocked(): bool { return $this->locked; }
    public function setLocked(bool $locked): static { $this->locked = $locked; return $this; }

    public function touch(): static
    {
        $this->lastSeenAt = new \DateTimeImmutable();

        return $this;
    }
}
