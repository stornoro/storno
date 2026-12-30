<?php

namespace App\Service;

use App\Service\Backup\BackupScope;
use App\Service\Backup\DetachedReferences;
use App\Service\Backup\ForeignKeyMap;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * Purges data belonging to a company, in three scopes:
 *
 *  - purge(): the company's documents, partners and catalogue, listed below, for a company
 *    reset. Settings and integrations stay (SPV documents, declarations, the cash register,
 *    webhooks, Stripe links, backup jobs). When adding a new entity with a company_id column
 *    that a reset should clear, add it here.
 *  - purgeForDeletion(): purge() and then every other row that points at the company through a
 *    foreign key, found from the schema, for a hard delete of the company.
 *  - purgeBackupScope(): only the tables a company backup holds (BackupScope), for a restore
 *    that replaces the existing data. Receipts, trial balances, declarations and the rest stay.
 *
 * Tables are deleted children first. Rows of other tables that point at a deleted row are
 * found from the schema's foreign keys: a nullable reference is set to NULL, a row whose NOT NULL
 * column points at a deleted row is deleted with it. Neither method opens a transaction: the
 * caller runs it inside its own, so a failure further on undoes the purge too.
 */
class CompanyDataPurger
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly \App\Service\Cache\CompanyStatsCache $statsCache,
    ) {}

    /**
     * Deletes the company's rows of the tables a backup holds, and nothing else. Rows outside the
     * backup that pointed at them are detached and returned, so the restore can point them at the
     * restored rows again.
     */
    public function purgeBackupScope(Connection $conn, string $companyId, ?ForeignKeyMap $keys = null): DetachedReferences
    {
        $this->logger->info('CompanyDataPurger: Starting backup-scope purge.', ['companyId' => $companyId]);
        $keys ??= ForeignKeyMap::load($conn);

        $idsSql = [];
        foreach (BackupScope::restoreOrder() as $table) {
            $idsSql[$table] = BackupScope::rowsSql($table, 't.id');
        }

        $detached = new DetachedReferences();
        $this->detachOutsideReferences($conn, $keys, $companyId, $idsSql, $detached);
        $this->clearSelfReferences($conn, $keys, $companyId, BackupScope::COMPANY_TABLES);

        foreach (BackupScope::deleteOrder() as $table) {
            $parent = BackupScope::parentOf($table);
            if ($parent === null) {
                $conn->executeStatement("DELETE FROM `$table` WHERE company_id = ?", [$companyId]);
            } else {
                [$column, $parentTable] = $parent;
                $conn->executeStatement(
                    "DELETE c FROM `$table` c INNER JOIN `$parentTable` p ON c.`$column` = p.id WHERE p.company_id = ?",
                    [$companyId],
                );
            }
        }

        $this->statsCache->invalidate($companyId);
        $this->logger->info('CompanyDataPurger: Backup-scope purge completed.', [
            'companyId' => $companyId,
            'nulledReferences' => count($detached->nulled),
            'removedRows' => count($detached->removed),
        ]);

        return $detached;
    }

    /**
     * Delete all company-scoped data. Does NOT delete the company row itself.
     */
    public function purge(Connection $conn, string $companyId, ?ForeignKeyMap $keys = null): void
    {
        $this->logger->info('CompanyDataPurger: Starting purge.', ['companyId' => $companyId]);
        // ── 1. Deep children (joined through parent) ──────────────
        $joinDeletes = [
            // invoice children
            ['invoice_line', 'invoice_id', 'invoice'],
            ['invoice_attachment', 'invoice_id', 'invoice'],
            ['document_event', 'invoice_id', 'invoice'],
            ['invoice_share_token', 'invoice_id', 'invoice'],
            // proforma children
            ['proforma_invoice_line', 'proforma_invoice_id', 'proforma_invoice'],
            // recurring children
            ['recurring_invoice_line', 'recurring_invoice_id', 'recurring_invoice'],
            // delivery note children
            ['delivery_note_line', 'delivery_note_id', 'delivery_note'],
            // receipt children
            ['receipt_line', 'receipt_id', 'receipt'],
            // email log children
            ['email_event', 'email_log_id', 'email_log'],
            // trial balance children
            ['trial_balance_row', 'trial_balance_id', 'trial_balance'],
        ];

        // ── Company-level tables (order matters for FKs) ───────
        $companyTables = [
            'product_code_claim',
            'product_ai_run',
            'product_grouping_suggestion',
            'anaf_token_link',
            'borderou_transaction',
            'trial_balance',
            'email_log',
            'email_template',
            'receipt',
            'proforma_invoice',
            'recurring_invoice',
            'delivery_note',
            'vat_rate',
            'payment',
            'efactura_message',
            'invoice',
            'client',
            'supplier',
            'product',
            'bank_account',
            'document_series',
            // Clients, suppliers, invoices, payments and receipts point at their import job.
            'import_job',
        ];

        // Rows of other tables that point at rows deleted below (case files, e-invoice
        // submissions, product aliases, supplier product mappings) are detached first.
        $keys ??= ForeignKeyMap::load($conn);
        $idsSql = [];
        foreach ($joinDeletes as [$child, $fk, $parent]) {
            if ($keys->hasId($child)) {
                $idsSql[$child] = "SELECT t.id FROM `$child` t INNER JOIN `$parent` p ON t.`$fk` = p.id WHERE p.company_id = ?";
            }
        }
        foreach ($companyTables as $table) {
            if ($keys->hasId($table)) {
                $idsSql[$table] = "SELECT t.id FROM `$table` t WHERE t.company_id = ?";
            }
        }
        $this->detachOutsideReferences($conn, $keys, $companyId, $idsSql, null);
        $this->clearSelfReferences($conn, $keys, $companyId, $companyTables);

        foreach ($joinDeletes as [$child, $fk, $parent]) {
            $conn->executeStatement(
                "DELETE c FROM `$child` c INNER JOIN `$parent` p ON c.`$fk` = p.id WHERE p.company_id = ?",
                [$companyId]
            );
        }

        // Insights summary tables hold no foreign keys; they go by company id.
        foreach (['party_month_stats', 'item_month_stats', 'line_item'] as $summaryTable) {
            $conn->executeStatement("DELETE FROM `$summaryTable` WHERE company_id = ?", [$companyId]);
        }

        // ── 2. Null out FKs referencing invoice ─────────────────────
        $conn->executeStatement(
            'UPDATE invoice SET parent_document_id = NULL WHERE company_id = ?',
            [$companyId]
        );
        $conn->executeStatement(
            'UPDATE receipt SET converted_invoice_id = NULL WHERE company_id = ?',
            [$companyId]
        );
        $conn->executeStatement(
            'UPDATE proforma_invoice SET converted_invoice_id = NULL WHERE company_id = ?',
            [$companyId]
        );
        $conn->executeStatement(
            'UPDATE delivery_note SET converted_invoice_id = NULL WHERE company_id = ?',
            [$companyId]
        );

        foreach ($companyTables as $table) {
            $conn->executeStatement(
                "DELETE FROM `$table` WHERE company_id = ?",
                [$companyId]
            );
        }

        // The rows were deleted with plain SQL, which the ORM listener does not see.
        $this->statsCache->invalidate($companyId);

        $this->logger->info('CompanyDataPurger: Purge completed.', ['companyId' => $companyId]);
    }

    /**
     * Storage keys of the files held by rows that only a deletion removes: SPV documents,
     * declarations (XML, PDF, receipt) and backup archives. Read them before purgeForDeletion()
     * and delete the files once its transaction has committed, so a rollback keeps them.
     *
     * Every one of these keys starts with a folder named after the company; a key that does not
     * contain the company id is left out, so a wrong row can never point the cleanup at another
     * company's file.
     *
     * @return list<string>
     */
    public function deletionFiles(Connection $conn, string $companyId): array
    {
        $paths = $conn->fetchFirstColumn(
            'SELECT pdf_path FROM spv_document WHERE company_id = ? AND pdf_path IS NOT NULL
             UNION SELECT xml_path FROM tax_declaration WHERE company_id = ? AND xml_path IS NOT NULL
             UNION SELECT pdf_path FROM tax_declaration WHERE company_id = ? AND pdf_path IS NOT NULL
             UNION SELECT recipisa_path FROM tax_declaration WHERE company_id = ? AND recipisa_path IS NOT NULL
             UNION SELECT storage_path FROM backup_job WHERE company_id = ? AND storage_path IS NOT NULL
             UNION SELECT f.path FROM dosar_file f JOIN dosar d ON d.id = f.dosar_id WHERE d.company_id = ? AND f.path IS NOT NULL',
            array_fill(0, 6, $companyId),
        );

        return array_values(array_filter(
            array_map('strval', $paths),
            static fn (string $path): bool => $path !== '' && str_contains($path, $companyId),
        ));
    }

    /**
     * Deletes everything that points at the company, so the company row itself can go next:
     * purge() first, then the rows of every table with a foreign key to company (SPV documents
     * and requests, declarations, the cash register, webhooks, Stripe links, e-invoice settings,
     * backup jobs, unsubscribes, and the tables whose key cascades). The tables come from the
     * schema, so one added later is covered without a change here. Rows of other tables that
     * point at the deleted rows are detached the same way purge() detaches them.
     *
     * Opens no transaction: the caller deletes the company row in the same one.
     */
    public function purgeForDeletion(Connection $conn, string $companyId): void
    {
        $this->purgeEveryTable($conn, $companyId, [], 'Deletion');
    }

    /**
     * Tables a reset keeps: who may open the company, and the recipients who asked to receive no
     * more emails (their opt-out must outlive the data).
     */
    public const RESET_KEEPS = ['membership_allowed_companies', 'email_unsubscribe'];

    /**
     * Empties the company for a reset: the same tables as a deletion, minus RESET_KEEPS, and the
     * company row stays. Opens no transaction: the caller recreates the defaults in the same one.
     */
    public function purgeForReset(Connection $conn, string $companyId): void
    {
        $this->purgeEveryTable($conn, $companyId, self::RESET_KEEPS, 'Reset');
    }

    /**
     * @param list<string> $keep tables pointing at company that are left alone
     */
    private function purgeEveryTable(Connection $conn, string $companyId, array $keep, string $label): void
    {
        $keys = ForeignKeyMap::load($conn);
        $this->purge($conn, $companyId, $keys);

        // table => its columns that point at company. A key that sets NULL on delete is left to
        // the database: those rows (remote sign requests) belong to a user, not to the company.
        $columns = [];
        foreach ($keys->to('company') as $key) {
            if ($key['table'] !== 'company' && $key['onDelete'] !== 'SET NULL' && !\in_array($key['table'], $keep, true)) {
                $columns[$key['table']][] = $key['column'];
            }
        }
        $where = static fn (string $table): string => sprintf(
            '? IN (%s)',
            implode(', ', array_map(static fn (string $c): string => "t.`$c`", $columns[$table])),
        );

        $idsSql = [];
        foreach (array_keys($columns) as $table) {
            if ($keys->hasId($table)) {
                $idsSql[$table] = sprintf('SELECT t.id FROM `%s` t WHERE %s', $table, $where($table));
            }
        }
        $this->detachOutsideReferences($conn, $keys, $companyId, $idsSql, null);
        $this->clearSelfReferences($conn, $keys, $companyId, array_values(array_filter(array_keys($columns), $keys->hasCompanyId(...))));

        $deleted = [];
        foreach ($this->childrenFirst($keys, array_keys($columns)) as $table) {
            $deleted[$table] = $conn->executeStatement(sprintf('DELETE t FROM `%s` t WHERE %s', $table, $where($table)), [$companyId]);
        }

        $this->logger->info(sprintf('CompanyDataPurger: %s purge completed.', $label), [
            'companyId' => $companyId,
            'deleted' => array_filter($deleted),
        ]);
    }

    /**
     * Orders tables so that a table comes before every table it points at. References of a table
     * to itself are left out, clearSelfReferences() handles them.
     *
     * @param list<string> $tables
     *
     * @return list<string>
     */
    private function childrenFirst(ForeignKeyMap $keys, array $tables): array
    {
        $inSet = array_fill_keys($tables, true);
        // table => tables of the set that point at it and are not deleted yet
        $pointedAtBy = array_fill_keys($tables, []);
        foreach ($tables as $table) {
            foreach ($keys->from($table) as $key) {
                if ($key['refTable'] !== $table && isset($inSet[$key['refTable']])) {
                    $pointedAtBy[$key['refTable']][$table] = true;
                }
            }
        }

        $ordered = [];
        while ($pointedAtBy !== []) {
            $free = array_keys(array_filter($pointedAtBy, static fn (array $by): bool => $by === []));
            if ($free === []) {
                // A cycle. purge() has emptied the document tables where cycles live; whatever is
                // left goes in schema order, and a key that still blocks fails the transaction.
                return [...$ordered, ...array_keys($pointedAtBy)];
            }
            foreach ($free as $table) {
                $ordered[] = $table;
                unset($pointedAtBy[$table]);
                foreach ($pointedAtBy as &$by) {
                    unset($by[$table]);
                }
                unset($by);
            }
        }

        return $ordered;
    }

    /**
     * Detaches rows outside the purged tables that point at rows about to be deleted. A nullable
     * reference is set to NULL; a row whose NOT NULL column points at a doomed row is deleted.
     * With $keep given, both are recorded so a restore can put them back.
     *
     * Rows to delete are handled before references to null, so a row that has both kinds is
     * recorded as it was, with every reference intact.
     *
     * @param array<string, string> $idsSql purged table => SQL selecting the ids of the company's rows (one ? for the company id)
     */
    private function detachOutsideReferences(Connection $conn, ForeignKeyMap $keys, string $companyId, array $idsSql, ?DetachedReferences $keep): void
    {
        $outside = [];
        foreach (array_keys($idsSql) as $table) {
            foreach ($keys->to($table) as $key) {
                if (!isset($idsSql[$key['table']])) {
                    $outside[] = $key;
                }
            }
        }

        $removed = [];
        foreach ($outside as $key) {
            if ($key['nullable'] && $keys->hasId($key['table'])) {
                continue;
            }
            $where = sprintf('`%s` IN (%s)', $key['column'], $idsSql[$key['refTable']]);
            if ($keep !== null) {
                foreach ($conn->fetchAllAssociative(sprintf('SELECT * FROM `%s` WHERE %s', $key['table'], $where), [$companyId]) as $row) {
                    $identity = $key['table'] . '|' . ($row['id'] ?? json_encode($row));
                    if (!isset($removed[$identity])) {
                        $removed[$identity] = true;
                        $keep->removed[] = ['table' => $key['table'], 'row' => $row];
                    }
                }
            }
            $conn->executeStatement(sprintf('DELETE FROM `%s` WHERE %s', $key['table'], $where), [$companyId]);
        }

        foreach ($outside as $key) {
            if (!$key['nullable'] || !$keys->hasId($key['table'])) {
                continue;
            }
            $where = sprintf('`%s` IN (%s)', $key['column'], $idsSql[$key['refTable']]);
            if ($keep !== null) {
                foreach ($conn->fetchAllAssociative(sprintf('SELECT id, `%s` AS ref FROM `%s` WHERE %s', $key['column'], $key['table'], $where), [$companyId]) as $row) {
                    $keep->nulled[] = ['table' => $key['table'], 'column' => $key['column'], 'id' => (string) $row['id'], 'refTable' => $key['refTable'], 'ref' => (string) $row['ref']];
                }
            }
            $conn->executeStatement(sprintf('UPDATE `%s` SET `%s` = NULL WHERE %s', $key['table'], $key['column'], $where), [$companyId]);
        }
    }

    /**
     * A table that points at itself (a credit note at its invoice, a refund at its receipt) cannot
     * lose all its rows in one DELETE while the references are set: MySQL checks each row as it
     * goes. The references are cleared first.
     *
     * @param list<string> $tables tables with a company_id column
     */
    private function clearSelfReferences(Connection $conn, ForeignKeyMap $keys, string $companyId, array $tables): void
    {
        foreach ($tables as $table) {
            foreach ($keys->from($table) as $key) {
                if ($key['refTable'] === $table && $key['nullable']) {
                    $conn->executeStatement(
                        sprintf('UPDATE `%s` SET `%s` = NULL WHERE company_id = ? AND `%s` IS NOT NULL', $table, $key['column'], $key['column']),
                        [$companyId],
                    );
                }
            }
        }
    }
}
