<?php

declare(strict_types=1);

namespace App\Service\Product;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The rules every product merge follows, whoever proposes it (app:products:group, the AI pass,
 * a suggestion the user accepts).
 *
 * Survivor of a group: the product with a code first, then a product marked by the user (source
 * manual or import:*, or a category or a description), then the one with the most invoice lines,
 * then the oldest, then the lowest id.
 *
 * A duplicate is never deleted when the user made it (source manual or import:*), when it has a
 * code other than the survivor's, or when its category, description, colour, NC, CPV or SGR
 * amount differs from a value the survivor already has.
 *
 * The product rows these methods take are the ones fetchProducts() returns.
 */
class ProductMergeRules
{
    private const PRODUCT_SQL = "SELECT p.id, p.name, p.unit_of_measure, p.vat_rate, p.source, p.code, p.category_id, MD5(NULLIF(p.description, '')) AS description_hash,
                p.color, p.nc_code, p.cpv_code, p.sgr_amount, p.created_at, p.match_key, p.auto_named, p.auto_coded_at,
                (EXISTS(SELECT 1 FROM invoice_line il JOIN invoice i ON i.id = il.invoice_id WHERE il.product_id = p.id AND (i.direction IS NULL OR i.direction <> 'incoming'))
                 OR EXISTS(SELECT 1 FROM proforma_invoice_line x WHERE x.product_id = p.id)
                 OR EXISTS(SELECT 1 FROM recurring_invoice_line x WHERE x.product_id = p.id)
                 OR EXISTS(SELECT 1 FROM delivery_note_line x WHERE x.product_id = p.id)
                 OR EXISTS(SELECT 1 FROM receipt_line x WHERE x.product_id = p.id)) AS has_outgoing,
                (SELECT COUNT(*) FROM invoice_line il WHERE il.product_id = p.id) AS line_count,
                EXISTS(SELECT 1 FROM product_alias a WHERE a.product_id = p.id AND a.locked = 1) AS pinned
         FROM product p WHERE p.company_id = :c AND p.deleted_at IS NULL";

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * The active products of a company, or only the given ones, keyed by id, with what the rules
     * read: code, marks, line count, outgoing use, and `pinned` (has an alias the user split off).
     *
     * @param list<string>|null $ids
     *
     * @return array<string, array<string, mixed>>
     */
    public function fetchProducts(string $companyId, ?array $ids = null): array
    {
        if ($ids === null) {
            return $this->conn->fetchAllAssociativeIndexed(self::PRODUCT_SQL, ['c' => $companyId]);
        }
        if ($ids === []) {
            return [];
        }

        return $this->conn->fetchAllAssociativeIndexed(self::PRODUCT_SQL . ' AND p.id IN (:ids)', ['c' => $companyId, 'ids' => $ids], ['ids' => ArrayParameterType::STRING]);
    }

    /**
     * The product code, lower case, or null when it has none. A code the app assigned itself
     * (A0001, still unchanged) counts as none: it says nothing about what the product is, so it
     * must not keep two products apart.
     */
    public static function code(array $p): ?string
    {
        $code = mb_strtolower(trim((string) $p['code']));
        if ($code === '' || self::automaticCode($p)) {
            return null;
        }

        return $code;
    }

    /** True when the product still carries the code ProductAutoCoder gave it. */
    public static function automaticCode(array $p): bool
    {
        return ($p['auto_coded_at'] ?? null) !== null && preg_match('/^A\d{4,}$/i', trim((string) $p['code'])) === 1;
    }

    /** Made by the user by hand or by an import. */
    public static function handMade(array $p): bool
    {
        return $p['source'] === 'manual' || str_starts_with((string) $p['source'], 'import:');
    }

    /** Hand-made, or given a category or a description. */
    public static function marked(array $p): bool
    {
        return self::handMade($p) || $p['category_id'] !== null || $p['description_hash'] !== null;
    }

    /**
     * Made by an automatic path and still named exactly like one of its lines.
     *
     * @param array<string, mixed> $texts line texts of the product as keys
     */
    public static function createdFromLine(array $p, array $texts): bool
    {
        return in_array($p['source'], ['api', 'anaf_sync'], true) && isset($texts[(string) $p['name']]);
    }

    /**
     * Named by a matcher, so a merge may rename it: marked auto_named, or an old automatic product
     * that has no match key yet and is still named after one of its lines.
     *
     * @param array<string, mixed> $texts line texts of the product as keys
     */
    public static function autoNamed(array $p, array $texts): bool
    {
        return (bool) $p['auto_named'] || ($p['match_key'] === null && self::createdFromLine($p, $texts));
    }

    /** Why a duplicate stays as it is, or null when it can be merged into the survivor. */
    public static function keepReason(array $survivor, array $duplicate): ?string
    {
        if (self::handMade($duplicate)) {
            return 'made by the user';
        }
        if (($code = self::code($duplicate)) !== null && $code !== self::code($survivor)) {
            return 'kept apart: different codes';
        }
        foreach (['category_id' => 'category', 'description_hash' => 'description', 'color', 'nc_code', 'cpv_code', 'sgr_amount'] as $column => $label) {
            $column = is_int($column) ? $label : $column;
            if ($survivor[$column] !== null && $duplicate[$column] !== null && (string) $survivor[$column] !== (string) $duplicate[$column]) {
                return 'different ' . str_replace('_', ' ', $label);
            }
        }

        return null;
    }

    /**
     * The ids ordered by the survivor rule: the survivor first.
     *
     * @param list<string> $ids
     * @param array<string, array<string, mixed>> $products
     *
     * @return list<string>
     */
    public static function survivorFirst(array $ids, array $products): array
    {
        usort($ids, static function (string $x, string $y) use ($products): int {
            $a = $products[$x];
            $b = $products[$y];

            return [self::code($b) !== null, self::marked($b), self::automaticCode($b), (int) $b['line_count'], $a['created_at'], $x]
                <=> [self::code($a) !== null, self::marked($a), self::automaticCode($a), (int) $a['line_count'], $b['created_at'], $y];
        });

        return array_values($ids);
    }
}
