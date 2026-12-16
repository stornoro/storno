<?php

declare(strict_types=1);

namespace App\Service\Product\Ai;

use App\Command\Support\CommandProgress;
use App\Entity\Company;
use App\Entity\ProductAlias;
use App\Entity\ProductGroupingSuggestion;
use App\Service\Product\ProductAliasService;
use App\Service\Product\ProductAutoCoder;
use App\Service\Product\ProductCategoryCreator;
use App\Service\Product\ProductMergeRules;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Applies an answer that passed ProductAiContract to one company. A model's group is never merged
 * here: a small model is sure about wrong pairs too (a monthly and a yearly plan of one service).
 * Every group that can be merged at all is stored as an open suggestion, and the user accepts or
 * dismisses it on the product list.
 *
 * Rejected, never stored (no user decision can merge these):
 * - an id that is not a product of the company, or a deleted product;
 * - two different non-empty codes (a code the app assigned does not count);
 * - a set that holds every product of a set the user dismissed.
 *
 * Stored with the checks that failed, one per line as `code: detail`, so the list can show them
 * and put the suggestions with none first:
 * - `units`, `vat`: different units of measure or VAT rates;
 * - `suppliers`: different suppliers, when each side has some (a product with no received line has none);
 * - `split`: a product with an alias the user split off;
 * - `kept`: a product app:products:group would not delete (ProductMergeRules::keepReason against the
 *   survivor: made by the user, a different category, description, colour, NC, CPV or SGR amount).
 *
 * A set already stored (any status) is skipped, so the same answer applied twice stores nothing
 * new. mergeGroup() does the merge when the user accepts.
 *
 * Categories go only to products with none, at or above CATEGORY_CONFIDENCE, matched to an
 * existing category by ProductCategoryCreator::matchKey, else created, NEW_CATEGORY_CAP at most
 * per call.
 */
class ProductAiApplier
{
    public function __construct(
        private readonly Connection $conn,
        private readonly ProductMergeRules $rules,
        private readonly ProductAliasService $aliases,
        private readonly ProductAutoCoder $autoCoder,
        private readonly ProductCategoryCreator $categoryCreator,
    ) {
    }

    /**
     * @param array{groups: list<array{productIds: list<string>, name: string, confidence: float, reason: string}>,
     *              categories: list<array{productId: string, category: string, confidence: float}>} $answer
     * @param callable(string): void $say receives one line per decision
     *
     * @return array<string, int> suggested, rejected, unchanged, failed, categorised, categoriesCreated, categoriesSkipped
     */
    public function apply(Company $company, array $answer, bool $dryRun, callable $say, ?CommandProgress $progress = null): array
    {
        $companyId = $company->getId()->toRfc4122();
        $counts = array_fill_keys(['suggested', 'rejected', 'unchanged', 'failed', 'categorised', 'categoriesCreated', 'categoriesSkipped'], 0);
        $count = static function (string $key) use (&$counts, $progress): void {
            ++$counts[$key];
            $progress?->count($key);
        };

        $known = [];
        $dismissed = [];
        foreach ($this->conn->fetchAllAssociative('SELECT set_hash, status, product_ids FROM product_grouping_suggestion WHERE company_id = :c', ['c' => $companyId]) as $row) {
            $known[$row['set_hash']] = $row['status'];
            if ($row['status'] === ProductGroupingSuggestion::STATUS_DISMISSED) {
                $dismissed[] = json_decode((string) $row['product_ids'], true) ?: [];
            }
        }

        foreach ($this->joinSameReference($answer['groups']) as $group) {
            $ids = ProductGroupingSuggestion::normalizeIds($group['productIds']);
            $hash = ProductGroupingSuggestion::hashOf($ids);
            try {
                $count($this->group($companyId, $ids, $hash, $group, $known, $dismissed, $dryRun, $say));
            } catch (\Throwable $e) {
                $count('failed');
                $say(sprintf('failed: %s (%s)', $this->label($ids), $e->getMessage()));
            }
            $progress?->advance();
        }

        $this->categories($company, $answer['categories'], $dryRun, $say, $count, $progress);

        return $counts;
    }

    /**
     * A small model often answers with pairs: two groups with the same proposed name for one
     * subscription under four wordings. Groups whose names are equal and carry a reference number
     * of five digits or more (a contract or client number) are joined into one, with the lowest
     * confidence of the parts. The joined group still goes through every check. Names without
     * such a number are left as the model gave them: "Chirie" twice may be two rentals.
     *
     * @param list<array{productIds: list<string>, name: string, confidence: float|int, reason?: string}> $groups
     *
     * @return list<array{productIds: list<string>, name: string, confidence: float|int, reason?: string}>
     */
    private function joinSameReference(array $groups): array
    {
        $out = [];
        $at = [];
        foreach ($groups as $group) {
            $name = (string) ($group['name'] ?? '');
            $key = preg_match('/\d{5,}/', $name) === 1
                ? mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($name)))
                : null;
            if ($key === null || !isset($at[$key])) {
                if ($key !== null) {
                    $at[$key] = count($out);
                }
                $out[] = $group;
                continue;
            }
            $first = &$out[$at[$key]];
            $first['productIds'] = array_values(array_unique(array_merge($first['productIds'], $group['productIds'])));
            $first['confidence'] = min((float) $first['confidence'], (float) $group['confidence']);
            unset($first);
        }

        return $out;
    }

    /**
     * Why these products can never be one, whatever the user says, or null: an id outside the
     * company, a deleted product, two different codes.
     *
     * @param list<string> $ids
     */
    public function hardCheck(string $companyId, array $ids): ?string
    {
        $rows = $this->conn->fetchAllAssociativeIndexed(
            'SELECT id, company_id, deleted_at, name, code, auto_coded_at FROM product WHERE id IN (:ids)',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::STRING],
        );
        $codes = [];
        foreach ($ids as $id) {
            $row = $rows[$id] ?? null;
            if ($row === null || $row['company_id'] !== $companyId) {
                return sprintf('%s is not a product of this company', $id);
            }
            if ($row['deleted_at'] !== null) {
                return sprintf('"%s" is deleted', $row['name']);
            }
            if (($code = ProductMergeRules::code($row)) !== null) {
                $codes[$code] = (string) $row['code'];
            }
        }
        if (count($codes) > 1) {
            ksort($codes);

            return sprintf('different codes (%s)', implode(', ', $codes));
        }

        return null;
    }

    /**
     * Merges the products of an accepted suggestion into the survivor ProductMergeRules picks,
     * renames it when a matcher named it, and gives it an automatic code when ProductAutoCoder's
     * conditions hold. The moved aliases get origin `manual`: the user decided. A product with a
     * split-off alias is merged too, its locked aliases stay locked on the survivor. The caller
     * holds the transaction and has run hardCheck().
     *
     * @param list<string> $ids
     *
     * @return array{survivor: string, merged: list<string>, name: ?string, code: ?string}
     */
    public function mergeGroup(string $companyId, array $ids, string $proposedName): array
    {
        $products = $this->rules->fetchProducts($companyId, $ids);
        if (count($products) < 2) {
            throw new \DomainException('Fewer than two of these products are still active.');
        }
        $order = ProductMergeRules::survivorFirst(array_map('strval', array_keys($products)), $products);
        $survivorId = $order[0];
        $survivor = $products[$survivorId];
        $texts = array_flip($this->lineTexts($survivorId));

        $this->aliases->merge($companyId, $survivorId, array_slice($order, 1), ProductAlias::ORIGIN_MANUAL, true);

        $name = mb_substr(trim($proposedName), 0, 255);
        $renamed = null;
        if ($name !== '' && $name !== $survivor['name'] && ProductMergeRules::autoNamed($survivor, $texts)) {
            $this->conn->executeStatement('UPDATE product SET name = :n, auto_named = 1, updated_at = NOW() WHERE id = :id', ['n' => $name, 'id' => $survivorId]);
            $renamed = $name;
        }

        return ['survivor' => $survivorId, 'merged' => array_slice($order, 1), 'name' => $renamed, 'code' => $this->autoCode($companyId, $survivorId)];
    }

    /**
     * @param list<string> $ids
     * @param array<string, string> $known set hash => status
     * @param list<list<string>> $dismissed
     */
    private function group(string $companyId, array $ids, string $hash, array $group, array &$known, array $dismissed, bool $dryRun, callable $say): string
    {
        if (isset($known[$hash])) {
            $say(sprintf('skip: %s, already %s', $this->label($ids), $known[$hash]));

            return 'unchanged';
        }
        foreach ($dismissed as $set) {
            if ($set !== [] && array_diff($set, $ids) === []) {
                $say(sprintf('reject: %s (the user said %s are different)', $this->label($ids), $this->label($set)));

                return 'rejected';
            }
        }
        if (($hard = $this->hardCheck($companyId, $ids)) !== null) {
            $say(sprintf('reject: %s (%s)', $this->label($ids), $hard));

            return 'rejected';
        }

        $products = $this->rules->fetchProducts($companyId, $ids);
        $checks = $this->softChecks($ids, $products);
        $say(sprintf('suggest: %s%s, proposed name "%s"', $this->names($ids, $products), $checks !== [] ? ' (' . implode('; ', $checks) . ')' : '', $group['name']));
        if (!$dryRun) {
            $this->insertSuggestion($companyId, $ids, $group, $checks);
        }
        $known[$hash] = ProductGroupingSuggestion::STATUS_OPEN;

        return 'suggested';
    }

    /**
     * The checks a group that passed hardCheck fails, each as `code: detail` (see the class doc).
     *
     * @param list<string> $ids
     * @param array<string, array<string, mixed>> $products
     *
     * @return list<string>
     */
    private function softChecks(array $ids, array $products): array
    {
        $reasons = [];
        $units = array_unique(array_map(static fn (array $p): string => mb_strtolower(trim((string) $p['unit_of_measure'])), $products));
        sort($units);
        if (count($units) > 1) {
            $reasons[] = 'units: ' . implode(', ', $units);
        }
        $rates = array_unique(array_map(static fn (array $p): string => number_format((float) $p['vat_rate'], 2, '.', ''), $products));
        sort($rates);
        if (count($rates) > 1) {
            $reasons[] = 'vat: ' . implode(', ', $rates);
        }

        $suppliers = [];
        foreach ($this->conn->fetchAllAssociative(
            "SELECT DISTINCT il.product_id, COALESCE(i.supplier_id, CONCAT('name:', LOWER(TRIM(i.sender_name)))) AS skey
             FROM invoice_line il JOIN invoice i ON i.id = il.invoice_id
             WHERE il.product_id IN (:ids) AND i.direction = 'incoming' AND i.deleted_at IS NULL
               AND (i.supplier_id IS NOT NULL OR TRIM(COALESCE(i.sender_name, '')) <> '')",
            ['ids' => $ids],
            ['ids' => ArrayParameterType::STRING],
        ) as $row) {
            $suppliers[(string) $row['product_id']][] = (string) $row['skey'];
        }
        $sets = [];
        foreach ($suppliers as $keys) {
            sort($keys);
            $sets[implode(',', array_unique($keys))] = true;
        }
        if (count($sets) > 1) {
            $reasons[] = 'suppliers';
        }

        foreach ($ids as $id) {
            if ($products[$id]['pinned']) {
                $reasons[] = sprintf('split: "%s"', $this->oneLine($products[$id]['name']));
            }
        }

        $order = ProductMergeRules::survivorFirst($ids, $products);
        foreach (array_slice($order, 1) as $id) {
            if (($why = ProductMergeRules::keepReason($products[$order[0]], $products[$id])) !== null) {
                $reasons[] = sprintf('kept: "%s" %s', $this->oneLine($products[$id]['name']), $why);
            }
        }

        return $reasons;
    }

    /**
     * @param list<array{productId: string, category: string, confidence: float}> $entries
     */
    private function categories(Company $company, array $entries, bool $dryRun, callable $say, callable $count, ?CommandProgress $progress): void
    {
        $companyId = $company->getId()->toRfc4122();
        $byKey = [];
        foreach ($this->conn->fetchAllAssociative('SELECT id, name FROM product_category WHERE company_id = :c ORDER BY sort_order, name', ['c' => $companyId]) as $row) {
            $byKey[ProductCategoryCreator::matchKey((string) $row['name'])] ??= ['id' => (string) $row['id'], 'name' => (string) $row['name']];
        }
        $sortOrder = (int) $this->conn->fetchOne('SELECT COALESCE(MAX(sort_order), 0) FROM product_category WHERE company_id = :c', ['c' => $companyId]);
        $created = 0;

        $ids = array_column($entries, 'productId');
        $products = $ids === [] ? [] : $this->conn->fetchAllAssociativeIndexed(
            'SELECT id, name, category_id FROM product WHERE company_id = :c AND deleted_at IS NULL AND id IN (:ids)',
            ['c' => $companyId, 'ids' => $ids],
            ['ids' => ArrayParameterType::STRING],
        );

        foreach ($entries as $entry) {
            $progress?->advance();
            $product = $products[$entry['productId']] ?? null;
            if ($product === null || $product['category_id'] !== null || $entry['confidence'] < ProductAiContract::CATEGORY_CONFIDENCE) {
                // Not a product of this company, merged away, already in a category, or not sure enough.
                continue;
            }
            $key = ProductCategoryCreator::matchKey($entry['category']);
            $category = $byKey[$key] ?? null;
            $new = false;
            if ($category === null) {
                if ($created >= ProductAiContract::NEW_CATEGORY_CAP) {
                    $count('categoriesSkipped');
                    $say(sprintf('category skipped: "%s" for "%s", already %d new categories in this run', $entry['category'], $product['name'], ProductAiContract::NEW_CATEGORY_CAP));
                    continue;
                }
                ++$created;
                $new = true;
                $count('categoriesCreated');
                $category = $dryRun
                    ? ['id' => null, 'name' => mb_substr($entry['category'], 0, ProductCategoryCreator::NAME_LENGTH)]
                    : (function () use ($company, $entry, &$sortOrder): array {
                        $c = $this->categoryCreator->create($company, $entry['category'], null, ++$sortOrder);

                        return ['id' => $c->getId()->toRfc4122(), 'name' => $c->getName()];
                    })();
                $byKey[$key] = $category;
            }
            if (!$dryRun) {
                $this->conn->executeStatement(
                    'UPDATE product SET category_id = :cat, updated_at = NOW() WHERE id = :id AND company_id = :c AND category_id IS NULL AND deleted_at IS NULL',
                    ['cat' => $category['id'], 'id' => $entry['productId'], 'c' => $companyId],
                );
            }
            $count('categorised');
            $say(sprintf('category "%s"%s for "%s"', $category['name'], $new ? ' (new)' : '', $product['name']));
        }
    }

    /** The automatic code given to the product, or null. Same conditions as app:products:group. */
    private function autoCode(string $companyId, string $productId): ?string
    {
        $p = $this->conn->fetchAssociative(
            'SELECT code, auto_coded_at, unit_of_measure, EXISTS(SELECT 1 FROM product_alias a WHERE a.product_id = product.id AND a.locked = 1) AS pinned FROM product WHERE id = :id',
            ['id' => $productId],
        );
        if ($p === false || trim((string) $p['code']) !== '' || $p['auto_coded_at'] !== null || $p['pinned']) {
            return null;
        }
        $texts = (int) $this->conn->fetchOne(
            "SELECT COUNT(DISTINCT LEFT(TRIM(description), 255) COLLATE utf8mb4_bin) FROM invoice_line
             WHERE product_id = :id AND unit_of_measure = :u AND TRIM(description) <> ''",
            ['id' => $productId, 'u' => $p['unit_of_measure']],
        );
        if ($texts < 2 || $this->autoCoder->hasOutgoingLines($productId)) {
            return null;
        }
        $code = $this->autoCoder->claimNext($companyId);
        $this->conn->executeStatement(
            "UPDATE product SET code = :code, auto_coded_at = NOW(), updated_at = NOW() WHERE id = :id AND (code IS NULL OR code = '') AND auto_coded_at IS NULL",
            ['code' => $code, 'id' => $productId],
        );

        return $code;
    }

    /** @return list<string> the distinct line texts of a product */
    private function lineTexts(string $productId): array
    {
        return array_map('strval', $this->conn->fetchFirstColumn(
            "SELECT DISTINCT LEFT(TRIM(description), 255) COLLATE utf8mb4_bin FROM invoice_line WHERE product_id = :id AND TRIM(description) <> ''",
            ['id' => $productId],
        ));
    }

    /**
     * @param list<string> $ids
     * @param list<string> $checks
     */
    private function insertSuggestion(string $companyId, array $ids, array $group, array $checks): void
    {
        $ids = ProductGroupingSuggestion::normalizeIds($ids);
        // One check per line; a check that would not fit the column is left out whole.
        $stored = '';
        foreach ($checks as $check) {
            $next = $stored === '' ? $check : $stored . "\n" . $check;
            if (mb_strlen($next) > 500) {
                break;
            }
            $stored = $next;
        }
        $this->conn->executeStatement(
            'INSERT IGNORE INTO product_grouping_suggestion (id, company_id, set_hash, product_ids, proposed_name, confidence, reason, not_applied_reason, origin, status, created_at)
             VALUES (:id, :c, :hash, :ids, :name, :confidence, :reason, :checks, :origin, :status, NOW())',
            [
                'id' => Uuid::v7()->toRfc4122(), 'c' => $companyId, 'hash' => ProductGroupingSuggestion::hashOf($ids), 'ids' => json_encode($ids, JSON_THROW_ON_ERROR),
                'name' => mb_substr(trim((string) $group['name']), 0, 255), 'confidence' => number_format(max(0.0, min(1.0, (float) $group['confidence'])), 3, '.', ''),
                'reason' => mb_substr(trim((string) $group['reason']), 0, 500), 'checks' => $stored,
                'origin' => ProductGroupingSuggestion::ORIGIN_AI, 'status' => ProductGroupingSuggestion::STATUS_OPEN,
            ],
        );
    }

    /** A product name on one line, for the stored checks. */
    private function oneLine(mixed $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $name));
    }

    /** @param list<string> $ids */
    private function label(array $ids): string
    {
        return implode(', ', $ids);
    }

    /**
     * @param list<string> $ids
     * @param array<string, array<string, mixed>> $products
     */
    private function names(array $ids, array $products): string
    {
        return implode(', ', array_map(static fn (string $id): string => '"' . ($products[$id]['name'] ?? $id) . '"', $ids));
    }
}
