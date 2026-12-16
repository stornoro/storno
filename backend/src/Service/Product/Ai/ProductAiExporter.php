<?php

declare(strict_types=1);

namespace App\Service\Product\Ai;

use App\Service\Product\ProductMergeRules;
use Doctrine\DBAL\Connection;

/**
 * Builds what the AI product pass sends to a model for one company: its active products and its
 * category names. Nothing else leaves: no client names, invoice numbers, tax ids or invoice
 * amounts.
 *
 * Per product: id, name, up to 5 other line texts (aliases), unit, VAT rate, default price,
 * currency, code, whether it is on an outgoing document (`sold`), up to 3 names of the suppliers
 * behind its received lines, and its category name.
 *
 * Batches keep the products that share a supplier together. Products are linked when they share
 * a supplier; each linked set goes whole into one batch unless it alone is larger than a batch.
 * Sets are ordered by their first name (lower case), then id, so a batch number always means the
 * same products while the data stays the same.
 *
 * With a `since` time, only the products changed after it are taken, plus every product that
 * shares a supplier with one of them, as context. Changed means: created after it, updated after
 * it (a merge, a rename, a new category), or with a line text seen after it.
 */
class ProductAiExporter
{
    public const ALIASES = 5;
    public const SUPPLIERS = 3;

    /** SQL condition on product p for "changed after :since". */
    public const CHANGED_SQL = '(p.created_at >= :since OR p.updated_at >= :since OR EXISTS(SELECT 1 FROM product_alias a WHERE a.product_id = p.id AND a.last_seen_at >= :since))';

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * The products to send, split in batches of at most $size.
     *
     * @return list<list<array<string, mixed>>> each product in the shape of the export
     */
    public function batches(string $companyId, ?\DateTimeImmutable $since, int $size): array
    {
        $size = max(1, $size);
        $products = $this->conn->fetchAllAssociativeIndexed(
            'SELECT p.id, p.name, p.unit_of_measure, p.vat_rate, p.default_price, p.currency, p.code, p.auto_coded_at, c.name AS category
             FROM product p LEFT JOIN product_category c ON c.id = p.category_id
             WHERE p.company_id = :c AND p.deleted_at IS NULL AND p.is_active = 1',
            ['c' => $companyId],
        );
        if ($products === []) {
            return [];
        }

        // Supplier keys and names per product, most recent first. A supplier without a row in
        // `supplier` is known by the sender name on the invoice.
        $supplierRows = $this->conn->fetchAllAssociative(
            "SELECT il.product_id, COALESCE(i.supplier_id, CONCAT('name:', LOWER(TRIM(i.sender_name)))) AS skey,
                    COALESCE(s.name, i.sender_name) AS sname, MAX(i.issue_date) AS last_date
             FROM invoice_line il
             JOIN invoice i ON i.id = il.invoice_id
             JOIN product p ON p.id = il.product_id
             LEFT JOIN supplier s ON s.id = i.supplier_id
             WHERE p.company_id = :c AND p.deleted_at IS NULL AND i.company_id = :c AND i.direction = 'incoming' AND i.deleted_at IS NULL
               AND (i.supplier_id IS NOT NULL OR TRIM(COALESCE(i.sender_name, '')) <> '')
             GROUP BY il.product_id, skey, sname
             ORDER BY last_date DESC",
            ['c' => $companyId],
        );
        $supplierKeys = [];
        $supplierNames = [];
        foreach ($supplierRows as $row) {
            $id = (string) $row['product_id'];
            $supplierKeys[$id][(string) $row['skey']] = true;
            $name = trim((string) $row['sname']);
            if ($name !== '' && count($supplierNames[$id] ?? []) < self::SUPPLIERS && !in_array($name, $supplierNames[$id] ?? [], true)) {
                $supplierNames[$id][] = $name;
            }
        }

        $selected = array_keys($products);
        if ($since !== null) {
            $changed = $this->conn->fetchFirstColumn(
                'SELECT p.id FROM product p WHERE p.company_id = :c AND p.deleted_at IS NULL AND p.is_active = 1 AND ' . self::CHANGED_SQL,
                ['c' => $companyId, 'since' => $since->format('Y-m-d H:i:s')],
            );
            $keys = [];
            foreach ($changed as $id) {
                $keys += $supplierKeys[$id] ?? [];
            }
            $selected = array_flip($changed);
            foreach ($supplierKeys as $id => $own) {
                if (isset($products[$id]) && array_intersect_key($own, $keys) !== []) {
                    $selected[$id] = true;
                }
            }
            $selected = array_keys($selected);
            if ($selected === []) {
                return [];
            }
        }
        $selected = array_map('strval', $selected);

        $aliases = [];
        foreach ($this->conn->fetchAllAssociative(
            'SELECT product_id, name FROM product_alias WHERE company_id = :c ORDER BY last_seen_at DESC, name',
            ['c' => $companyId],
        ) as $row) {
            $id = (string) $row['product_id'];
            if (!isset($products[$id]) || $row['name'] === $products[$id]['name'] || count($aliases[$id] ?? []) >= self::ALIASES) {
                continue;
            }
            $aliases[$id][] = (string) $row['name'];
        }

        $sold = array_flip(array_map('strval', $this->conn->fetchFirstColumn(
            "SELECT il.product_id FROM invoice_line il JOIN invoice i ON i.id = il.invoice_id
              WHERE i.company_id = :c AND (i.direction IS NULL OR i.direction <> 'incoming') AND il.product_id IS NOT NULL
             UNION SELECT x.product_id FROM proforma_invoice_line x JOIN product p ON p.id = x.product_id WHERE p.company_id = :c
             UNION SELECT x.product_id FROM recurring_invoice_line x JOIN product p ON p.id = x.product_id WHERE p.company_id = :c
             UNION SELECT x.product_id FROM delivery_note_line x JOIN product p ON p.id = x.product_id WHERE p.company_id = :c
             UNION SELECT x.product_id FROM receipt_line x JOIN product p ON p.id = x.product_id WHERE p.company_id = :c",
            ['c' => $companyId],
        )));

        // Link the selected products that share a supplier.
        $parent = array_combine($selected, $selected);
        $find = static function (string $x) use (&$parent): string {
            while ($parent[$x] !== $x) {
                $parent[$x] = $parent[$parent[$x]];
                $x = $parent[$x];
            }

            return $x;
        };
        $firstOfKey = [];
        foreach ($selected as $id) {
            foreach (array_keys($supplierKeys[$id] ?? []) as $key) {
                if (!isset($firstOfKey[$key])) {
                    $firstOfKey[$key] = $id;
                    continue;
                }
                $a = $find($firstOfKey[$key]);
                $b = $find($id);
                if ($a !== $b) {
                    $parent[$b] = $a;
                }
            }
        }

        $sortKey = static fn (string $id): string => mb_strtolower(trim((string) $products[$id]['name'])) . "\0" . $id;
        $sets = [];
        foreach ($selected as $id) {
            $sets[$find($id)][] = $id;
        }
        foreach ($sets as &$set) {
            usort($set, static fn (string $a, string $b): int => strcmp($sortKey($a), $sortKey($b)));
        }
        unset($set);
        $sets = array_values($sets);
        usort($sets, static fn (array $a, array $b): int => strcmp($sortKey($a[0]), $sortKey($b[0])));

        $shape = function (string $id) use ($products, $aliases, $sold, $supplierNames): array {
            $p = $products[$id];
            // A code the app assigned itself is left out: the model would read two of them as two articles.
            $code = ProductMergeRules::automaticCode($p) ? '' : trim((string) $p['code']);

            return [
                'id' => $id,
                'name' => (string) $p['name'],
                'aliases' => $aliases[$id] ?? [],
                'unit' => (string) $p['unit_of_measure'],
                'vatRate' => (string) $p['vat_rate'],
                'defaultPrice' => (string) $p['default_price'],
                'currency' => (string) $p['currency'],
                'code' => $code === '' ? null : $code,
                'sold' => isset($sold[$id]),
                'suppliers' => $supplierNames[$id] ?? [],
                'category' => $p['category'] !== null ? (string) $p['category'] : null,
            ];
        };

        $batches = [];
        $current = [];
        foreach ($sets as $set) {
            if ($current !== [] && count($current) + count($set) > $size) {
                $batches[] = $current;
                $current = [];
            }
            foreach ($set as $id) {
                if (count($current) >= $size) {
                    $batches[] = $current;
                    $current = [];
                }
                $current[] = $shape($id);
            }
        }
        if ($current !== []) {
            $batches[] = $current;
        }

        return $batches;
    }

    /** @return list<string> */
    public function categoryNames(string $companyId): array
    {
        return array_map('strval', $this->conn->fetchFirstColumn(
            'SELECT name FROM product_category WHERE company_id = :c ORDER BY sort_order, name',
            ['c' => $companyId],
        ));
    }

    /**
     * The JSON object sent to the model for one batch.
     *
     * @param list<array<string, mixed>> $products
     *
     * @return array<string, mixed>
     */
    public function payload(string $companyId, array $products, int $batch, int $batches): array
    {
        return [
            'batch' => $batch,
            'batches' => $batches,
            'hasMore' => $batch < $batches,
            'categories' => $this->categoryNames($companyId),
            'products' => $products,
        ];
    }
}
