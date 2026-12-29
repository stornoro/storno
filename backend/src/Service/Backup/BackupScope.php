<?php

namespace App\Service\Backup;

/**
 * The tables a company backup holds. The backup exports them, a restore writes them back, and a
 * restore with "delete existing data" deletes only them. Everything else of the company (receipts,
 * SPV documents, declarations, case files, cash register, trial balances, settings, members) is
 * outside the backup and is never touched by a restore.
 *
 * Summary tables (party_month_stats, item_month_stats, line_item) are derived from the invoices:
 * they are not exported and are rebuilt after a restore.
 *
 * anaf_token_link is left out on purpose: a link is a one-time credential bound to a user and an
 * ANAF token, both outside the backup. Older archives that carry it restore without it.
 */
final class BackupScope
{
    /**
     * Tables with a company_id column, in restore order: each table comes after the tables it
     * references, so a restore can map every foreign key as it goes. A reference to the same
     * table or to a later one (invoice.parent_document_id) is filled in after all rows are in.
     */
    public const COMPANY_TABLES = [
        'import_job',
        'document_series',
        'bank_account',
        'vat_rate',
        'email_template',
        'product',
        'client',
        'supplier',
        'invoice',
        'proforma_invoice',
        'recurring_invoice',
        'delivery_note',
        'email_log',
        'payment',
        'efactura_message',
        'borderou_transaction',
    ];

    /**
     * Tables reached through a parent row, in restore order: [table, column, parent table].
     * A row of these tables belongs to the company of its parent.
     */
    public const CHILD_TABLES = [
        ['invoice_line', 'invoice_id', 'invoice'],
        ['invoice_attachment', 'invoice_id', 'invoice'],
        ['invoice_share_token', 'invoice_id', 'invoice'],
        ['document_event', 'invoice_id', 'invoice'],
        ['proforma_invoice_line', 'proforma_invoice_id', 'proforma_invoice'],
        ['recurring_invoice_line', 'recurring_invoice_id', 'recurring_invoice'],
        ['delivery_note_line', 'delivery_note_id', 'delivery_note'],
        ['email_event', 'email_log_id', 'email_log'],
    ];

    /**
     * Company tables whose rows belong to a row of another table in the backup: when a restore
     * keeps the existing parent instead of writing it again, it skips these rows too, so the
     * parent is not given a second set of payments.
     */
    public const OWNED_BY = [
        'payment' => ['invoice_id', 'invoice'],
    ];

    /**
     * @return list<string> every table, parents before children
     */
    public static function restoreOrder(): array
    {
        $tables = self::COMPANY_TABLES;
        foreach (self::CHILD_TABLES as [$child]) {
            $tables[] = $child;
        }

        return $tables;
    }

    /**
     * @return list<string> every table, children before parents
     */
    public static function deleteOrder(): array
    {
        return array_reverse(self::restoreOrder());
    }

    public static function contains(string $table): bool
    {
        static $tables = null;
        $tables ??= array_flip(self::restoreOrder());

        return isset($tables[$table]);
    }

    /**
     * @return array{0: string, 1: string}|null [column, parent table] for a child table
     */
    public static function parentOf(string $table): ?array
    {
        foreach (self::CHILD_TABLES as [$child, $column, $parent]) {
            if ($child === $table) {
                return [$column, $parent];
            }
        }

        return null;
    }

    /**
     * SQL selecting the company's rows of a table, with one positional parameter, the company id.
     * The alias of the table is `t`.
     */
    public static function rowsSql(string $table, string $select = 't.*'): string
    {
        $parent = self::parentOf($table);
        if ($parent === null) {
            return sprintf('SELECT %s FROM `%s` t WHERE t.company_id = ?', $select, $table);
        }

        return sprintf('SELECT %s FROM `%s` t INNER JOIN `%s` p ON t.`%s` = p.id WHERE p.company_id = ?', $select, $table, $parent[1], $parent[0]);
    }
}
