<?php

declare(strict_types=1);

namespace App\Entity;

use App\Doctrine\Type\UuidType;
use App\Repository\ProductGroupingSuggestionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * A set of products a reviewer (the AI pass) said are one product. Nothing is merged until the
 * user accepts it.
 *
 * `status`: `open` waits for the user; `accepted` the user merged them; `dismissed` the user said
 * they differ, and no later run proposes this set or a larger set that holds it again.
 *
 * `checks` (column not_applied_reason) lists the checks the set fails, one per line as
 * `code: detail` (codes in ProductAiApplier). Empty when it fails none.
 *
 * `setHash` is the SHA-1 of the sorted product ids, one row per set and company.
 * `productIds` holds the ids as a JSON array in a text column, so the column is the same on
 * MySQL and MariaDB.
 */
#[ORM\Entity(repositoryClass: ProductGroupingSuggestionRepository::class)]
#[ORM\Table(name: 'product_grouping_suggestion')]
#[ORM\UniqueConstraint(name: 'uniq_product_grouping_suggestion_set', columns: ['company_id', 'set_hash'])]
#[ORM\Index(name: 'idx_product_grouping_suggestion_status', columns: ['company_id', 'status'])]
class ProductGroupingSuggestion
{
    public const STATUS_OPEN = 'open';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_DISMISSED = 'dismissed';
    public const ORIGIN_AI = 'ai';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    #[ORM\Column(length: 40)]
    private string $setHash;

    #[ORM\Column(type: Types::TEXT)]
    private string $productIds;

    #[ORM\Column(length: 255)]
    private string $proposedName;

    #[ORM\Column(type: Types::DECIMAL, precision: 4, scale: 3)]
    private string $confidence;

    #[ORM\Column(length: 500)]
    private string $reason = '';

    #[ORM\Column(name: 'not_applied_reason', length: 500)]
    private string $checks = '';

    #[ORM\Column(length: 10)]
    private string $origin;

    #[ORM\Column(length: 10)]
    private string $status = self::STATUS_OPEN;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null;

    /** @param list<string> $productIds */
    public function __construct(Company $company, array $productIds, string $proposedName, float $confidence, string $reason, string $checks, string $origin, string $status = self::STATUS_OPEN)
    {
        $this->id = Uuid::v7();
        $this->company = $company;
        $ids = self::normalizeIds($productIds);
        $this->setHash = self::hashOf($ids);
        $this->productIds = json_encode($ids, JSON_THROW_ON_ERROR);
        $this->proposedName = mb_substr(trim($proposedName), 0, 255);
        $this->confidence = number_format(max(0.0, min(1.0, $confidence)), 3, '.', '');
        $this->reason = mb_substr(trim($reason), 0, 500);
        $this->checks = mb_substr(trim($checks), 0, 500);
        $this->origin = $origin;
        $this->status = $status;
        $this->createdAt = new \DateTimeImmutable();
        if ($status !== self::STATUS_OPEN) {
            $this->decidedAt = $this->createdAt;
        }
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    public static function normalizeIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map(static fn (string $id): string => strtolower(trim($id)), $ids)));
        sort($ids);

        return $ids;
    }

    /** @param list<string> $ids */
    public static function hashOf(array $ids): string
    {
        return sha1(implode(',', self::normalizeIds($ids)));
    }

    public function getId(): Uuid { return $this->id; }
    public function getCompany(): Company { return $this->company; }
    public function getSetHash(): string { return $this->setHash; }

    /** @return list<string> */
    public function getProductIds(): array
    {
        $ids = json_decode($this->productIds, true);

        return is_array($ids) ? array_values(array_filter($ids, 'is_string')) : [];
    }

    public function getProposedName(): string { return $this->proposedName; }
    public function getConfidence(): float { return (float) $this->confidence; }
    public function getReason(): string { return $this->reason; }
    /** @return list<array{code: string, detail: string}> */
    public function getChecks(): array
    {
        $out = [];
        foreach (preg_split('/\R/', $this->checks) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$code, $detail] = array_pad(explode(':', $line, 2), 2, '');
            $out[] = ['code' => trim($code), 'detail' => trim($detail)];
        }

        return $out;
    }
    public function getOrigin(): string { return $this->origin; }
    public function getStatus(): string { return $this->status; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getDecidedAt(): ?\DateTimeImmutable { return $this->decidedAt; }

    public function decide(string $status): static
    {
        $this->status = $status;
        $this->decidedAt = new \DateTimeImmutable();

        return $this;
    }
}
