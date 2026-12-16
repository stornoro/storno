<?php

declare(strict_types=1);

namespace App\Service\Product;

use App\Entity\Company;
use App\Entity\Product;
use App\Entity\ProductAlias;
use App\Entity\SupplierProductMapping;
use App\Repository\ProductAliasRepository;
use App\Service\Cache\CompanyStatsCache;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Writes the product a line text belongs to: attaches a text to a product, merges products
 * into one, and splits a text off into a product of its own.
 *
 * Neither a merge nor a split changes, clears or invents a product code: a merge refuses
 * products whose codes differ and keeps the survivor's, a split leaves the code on the original
 * product and gives the new one none.
 *
 * Every table with a product_id moves with a merge: invoice, proforma, recurring, delivery note
 * and receipt lines, the supplier mappings and the aliases. A split moves the lines of those
 * five tables whose text and unit equal the alias, the supplier mappings learned from that
 * text, and the alias itself. The insights tables are keyed by the line text, not by product,
 * so neither changes them; the product page reads invoice_line.product_id directly.
 */
class ProductAliasService implements ResetInterface
{
    public const LINE_TABLES = ['invoice_line', 'proforma_invoice_line', 'recurring_invoice_line', 'delivery_note_line', 'receipt_line'];
    /** Columns a duplicate hands to the survivor when the survivor has none. The code is never one of them. */
    private const FILLABLE = ['description', 'category_id', 'color', 'nc_code', 'cpv_code', 'sgr_amount'];

    /** @var array<string, ProductAlias> aliases created or read in this unit of work, by company|unit|name */
    private array $known = [];
    /** @var array<string, true> texts looked up in this unit of work that have no alias */
    private array $missing = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Connection $conn,
        private readonly ProductAliasRepository $aliases,
        private readonly CompanyStatsCache $statsCache,
    ) {
    }

    /** The alias for this exact text and unit, including one created earlier in this unit of work. */
    public function find(Company $company, string $name, string $unit): ?ProductAlias
    {
        $key = $this->key($company, $name, $unit);
        $alias = $this->known[$key] ?? null;
        if ($alias !== null && $this->entityManager->contains($alias)) {
            return $alias;
        }
        if (isset($this->missing[$key])) {
            return null;
        }
        $alias = $this->aliases->findExact($company, $name, $unit);
        if ($alias !== null) {
            $this->remember($key, $alias);
        } else {
            if (count($this->missing) > 5000) {
                $this->missing = [];
            }
            $this->missing[$key] = true;
        }

        return $alias;
    }

    /**
     * Aliases of this company and unit created in this unit of work and not yet flushed.
     *
     * @return list<ProductAlias>
     */
    public function pending(Company $company, string $unit): array
    {
        $prefix = $company->getId()->toRfc4122() . '|' . mb_strtolower($unit) . '|';
        $out = [];
        foreach ($this->known as $key => $alias) {
            if (str_starts_with($key, $prefix) && $this->entityManager->getUnitOfWork()->isScheduledForInsert($alias)) {
                $out[] = $alias;
            }
        }

        return $out;
    }

    /**
     * Ties a text to a product: creates the alias, or moves it and records who decided. A locked
     * alias only moves when the new assignment is locked too. Never flushes.
     */
    public function assign(Company $company, Product $product, string $name, string $unit, ?string $matchKey, string $origin, bool $locked = false): ProductAlias
    {
        $alias = $this->find($company, $name, $unit);
        if ($alias === null) {
            $alias = new ProductAlias($company, $product, $name, $unit, $matchKey, $origin);
            $alias->setLocked($locked);
            $this->entityManager->persist($alias);
            $key = $this->key($company, $name, $unit);
            unset($this->missing[$key]);
            $this->remember($key, $alias);

            return $alias;
        }
        if ($alias->isLocked() && !$locked) {
            return $alias->touch();
        }
        if ($alias->getProduct() !== $product) {
            $alias->setProduct($product)->setOrigin($origin);
        }
        if ($matchKey !== null) {
            $alias->setMatchKey($matchKey);
        }

        return $alias->setLocked($locked || $alias->isLocked())->touch();
    }

    /**
     * Moves everything that points at the duplicates to the survivor, gives the survivor the
     * fields it lacks and a duplicate has, then soft-deletes the duplicates. Works on the
     * database directly: entities already loaded are stale afterwards.
     *
     * A duplicate with an alias the user split off is refused, unless $userConfirmed says the user
     * asked for this very merge (an accepted suggestion); its locked aliases stay locked, now on
     * the survivor.
     *
     * @param list<string> $duplicateIds
     */
    public function merge(string $companyId, string $survivorId, array $duplicateIds, string $origin, bool $userConfirmed = false): void
    {
        $duplicateIds = array_values(array_diff(array_unique($duplicateIds), [$survivorId]));
        if ($duplicateIds === []) {
            return;
        }
        $ids = ['ids' => ArrayParameterType::STRING];

        $this->conn->transactional(function () use ($companyId, $survivorId, $duplicateIds, $origin, $ids, $userConfirmed): void {
            $found = (int) $this->conn->fetchOne(
                'SELECT COUNT(*) FROM product WHERE id IN (:ids) AND company_id = :c AND deleted_at IS NULL',
                ['ids' => $duplicateIds, 'c' => $companyId],
                $ids,
            );
            $survivor = $this->conn->fetchAssociative('SELECT * FROM product WHERE id = :s AND company_id = :c AND deleted_at IS NULL', ['s' => $survivorId, 'c' => $companyId]);
            if ($found !== count($duplicateIds) || $survivor === false) {
                throw new \DomainException('Every product of a merge must be an active product of the same company.');
            }
            if (!$userConfirmed && (int) $this->conn->fetchOne('SELECT COUNT(*) FROM product_alias WHERE product_id IN (:ids) AND locked = 1', ['ids' => $duplicateIds], $ids) > 0) {
                throw new \DomainException('A product split off by the user is not merged.');
            }
            // A code is never changed, cleared or moved: a duplicate may only carry the survivor's own code.
            // A code the app assigned itself (ProductMergeRules::automaticCode) does not count.
            $survivorCode = ProductMergeRules::code($survivor);
            foreach ($this->conn->fetchAllAssociative("SELECT code, auto_coded_at FROM product WHERE id IN (:ids) AND code IS NOT NULL AND code <> ''", ['ids' => $duplicateIds], $ids) as $row) {
                if (($code = ProductMergeRules::code($row)) !== null && $code !== $survivorCode) {
                    throw new \DomainException('Products with different codes are not merged, and a product with a code is the survivor.');
                }
            }

            $fill = [];
            $rows = $this->conn->fetchAllAssociative('SELECT * FROM product WHERE id IN (:ids) ORDER BY created_at, id', ['ids' => $duplicateIds], $ids);
            foreach (self::FILLABLE as $column) {
                if ($survivor[$column] !== null && $survivor[$column] !== '') {
                    continue;
                }
                foreach ($rows as $row) {
                    if ($row[$column] !== null && $row[$column] !== '') {
                        $fill[$column] = $row[$column];
                        break;
                    }
                }
            }
            if ($fill !== []) {
                $set = implode(', ', array_map(static fn (string $c): string => "`$c` = :$c", array_keys($fill)));
                $this->conn->executeStatement("UPDATE product SET $set, updated_at = NOW() WHERE id = :s", $fill + ['s' => $survivorId]);
            }

            $params = ['s' => $survivorId, 'ids' => $duplicateIds];
            foreach ([...self::LINE_TABLES, 'supplier_product_mapping'] as $table) {
                $this->conn->executeStatement("UPDATE `$table` SET product_id = :s WHERE product_id IN (:ids)", $params, $ids);
            }
            $this->conn->executeStatement('UPDATE product_alias SET product_id = :s, origin = :o WHERE product_id IN (:ids)', $params + ['o' => $origin], $ids);
            // The same soft delete as DELETE /products/{uuid}.
            $this->conn->executeStatement('UPDATE product SET deleted_at = NOW(), updated_at = NOW() WHERE id IN (:ids)', ['ids' => $duplicateIds], $ids);
        });

        $this->reset();
        $this->statsCache->invalidate($companyId);
    }

    /**
     * Makes a new product from one alias of $product and moves the lines with exactly that text
     * and unit to it. The alias is locked on the new product, so it is never grouped again.
     *
     * @return array{product: Product, movedLines: int}
     */
    public function split(Product $product, ProductAlias $alias): array
    {
        if ($alias->getProduct()->getId()?->equals($product->getId()) !== true) {
            throw new \DomainException('The alias does not belong to this product.');
        }
        if (count($this->aliases->findBy(['product' => $product])) < 2) {
            throw new \DomainException('A product with one name has nothing to split.');
        }

        $productId = $product->getId()->toRfc4122();
        $latest = $this->conn->fetchAssociative(
            'SELECT il.unit_price, il.vat_rate, il.vat_category_code
             FROM invoice_line il JOIN invoice i ON i.id = il.invoice_id
             WHERE il.product_id = :p AND LEFT(TRIM(il.description), 255) COLLATE utf8mb4_bin = :n AND il.unit_of_measure = :u
             ORDER BY i.issue_date DESC, i.created_at DESC LIMIT 1',
            ['p' => $productId, 'n' => $alias->getName(), 'u' => $alias->getUnitOfMeasure()],
        );

        $new = new Product();
        $new->setCompany($product->getCompany());
        $new->setName($alias->getName());
        $new->setUnitOfMeasure($alias->getUnitOfMeasure());
        $new->setDefaultPrice($latest ? (string) $latest['unit_price'] : $product->getDefaultPrice());
        $new->setVatRate($latest ? (string) $latest['vat_rate'] : $product->getVatRate());
        $new->setVatCategoryCode($latest ? (string) $latest['vat_category_code'] : $product->getVatCategoryCode());
        $new->setCurrency($product->getCurrency());
        $new->setIsService($product->isService());
        $new->setUsage($product->getUsage());
        $new->setSource($product->getSource());

        $moved = 0;
        $this->entityManager->wrapInTransaction(function () use ($new, $alias, $productId, &$moved): void {
            $this->entityManager->persist($new);
            $alias->setProduct($new)->setLocked(true)->setOrigin(ProductAlias::ORIGIN_MANUAL);
            $this->entityManager->flush();

            $params = ['new' => $new->getId()->toRfc4122(), 'old' => $productId, 'n' => $alias->getName(), 'u' => $alias->getUnitOfMeasure()];
            foreach (self::LINE_TABLES as $table) {
                $count = $this->conn->executeStatement(
                    "UPDATE `$table` SET product_id = :new
                     WHERE product_id = :old AND LEFT(TRIM(description), 255) COLLATE utf8mb4_bin = :n AND unit_of_measure = :u",
                    $params,
                );
                if ($table === 'invoice_line') {
                    $moved = $count;
                }
            }
            // What a supplier was remembered to call the old product by this exact text now means the new one.
            $this->conn->executeStatement(
                'UPDATE supplier_product_mapping SET product_id = :new, confirmed = 1 WHERE product_id = :old AND description_key = :k',
                ['new' => $params['new'], 'old' => $productId, 'k' => SupplierProductMapping::normalizeDescription($alias->getName())],
            );
        });

        $this->statsCache->invalidate($product->getCompany()->getId()->toRfc4122());

        return ['product' => $new, 'movedLines' => $moved];
    }

    public function reset(): void
    {
        $this->known = [];
        $this->missing = [];
    }

    private function remember(string $key, ProductAlias $alias): void
    {
        if (count($this->known) > 5000) {
            $this->known = [];
        }
        $this->known[$key] = $alias;
    }

    private function key(Company $company, string $name, string $unit): string
    {
        return $company->getId()->toRfc4122() . '|' . mb_strtolower($unit) . '|' . mb_substr(trim($name), 0, 255);
    }
}
