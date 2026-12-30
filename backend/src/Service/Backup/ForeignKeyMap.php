<?php

namespace App\Service\Backup;

use Doctrine\DBAL\Connection;

/**
 * The foreign keys of the live schema that point at an `id` column, read once from
 * information_schema. The purger and the restore use it so that a table or a reference added
 * later is handled without anyone remembering to list it here.
 */
final class ForeignKeyMap
{
    /**
     * @param list<array{table: string, column: string, refTable: string, nullable: bool, onDelete: string}> $keys    onDelete is the rule as MySQL names it: RESTRICT, CASCADE, SET NULL, NO ACTION
     * @param array<string, array<string, true>>                                                             $columns table => [column => true], only id and company_id
     */
    private function __construct(
        private readonly array $keys,
        private readonly array $columns,
    ) {
    }

    public static function load(Connection $conn): self
    {
        $keys = [];
        $rows = $conn->fetchAllAssociative(
            "SELECT k.TABLE_NAME AS tbl, k.COLUMN_NAME AS col, k.REFERENCED_TABLE_NAME AS ref, c.IS_NULLABLE AS nullable, r.DELETE_RULE AS on_delete
             FROM information_schema.KEY_COLUMN_USAGE k
             INNER JOIN information_schema.COLUMNS c
                ON c.TABLE_SCHEMA = k.TABLE_SCHEMA AND c.TABLE_NAME = k.TABLE_NAME AND c.COLUMN_NAME = k.COLUMN_NAME
             INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
             WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL AND k.REFERENCED_COLUMN_NAME = 'id'
             ORDER BY k.TABLE_NAME, k.COLUMN_NAME",
        );
        foreach ($rows as $row) {
            $keys[] = [
                'table' => (string) $row['tbl'],
                'column' => (string) $row['col'],
                'refTable' => (string) $row['ref'],
                'nullable' => $row['nullable'] === 'YES',
                'onDelete' => (string) $row['on_delete'],
            ];
        }

        $columns = [];
        foreach ($conn->fetchAllAssociative(
            "SELECT TABLE_NAME AS tbl, COLUMN_NAME AS col FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME IN ('id', 'company_id')",
        ) as $row) {
            $columns[(string) $row['tbl']][(string) $row['col']] = true;
        }

        return new self($keys, $columns);
    }

    /**
     * @return list<array{table: string, column: string, refTable: string, nullable: bool, onDelete: string}> keys declared on $table
     */
    public function from(string $table): array
    {
        return array_values(array_filter($this->keys, static fn (array $k): bool => $k['table'] === $table));
    }

    /**
     * @return list<array{table: string, column: string, refTable: string, nullable: bool, onDelete: string}> keys pointing at $table
     */
    public function to(string $table): array
    {
        return array_values(array_filter($this->keys, static fn (array $k): bool => $k['refTable'] === $table));
    }

    public function hasId(string $table): bool
    {
        return isset($this->columns[$table]['id']);
    }

    public function hasCompanyId(string $table): bool
    {
        return isset($this->columns[$table]['company_id']);
    }
}
