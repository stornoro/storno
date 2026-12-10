<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209090000 extends AbstractMigration
{
    /** Modules a company has when enabled_modules is NULL, now that pos is opt-in. */
    private const DEFAULT_MODULES = [
        'delivery_notes',
        'receipts',
        'proforma_invoices',
        'recurring_invoices',
        'reports',
        'cash_register',
        'efactura',
        'spv_messages',
    ];

    public function getDescription(): string
    {
        return 'POS becomes the opt-in module "pos": enable it for companies that already have a receipt not created by an import';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // Receipts made by a cash register import carry an import job. Nothing else marks a
        // receipt as a POS sale, so every other receipt counts as use of the POS.
        $usedPos = 'EXISTS (SELECT 1 FROM receipt r WHERE r.company_id = company.id AND r.import_job_id IS NULL)';

        // No module list means every default module, so spell the list out and add pos.
        $withPos = json_encode([...self::DEFAULT_MODULES, 'pos'], JSON_THROW_ON_ERROR);
        $this->addSql(sprintf(
            "UPDATE company SET enabled_modules = '%s' WHERE enabled_modules IS NULL AND %s",
            $withPos,
            $usedPos,
        ));

        $this->addSql(sprintf(
            "UPDATE company SET enabled_modules = JSON_ARRAY_APPEND(enabled_modules, '$', 'pos') WHERE enabled_modules IS NOT NULL AND NOT JSON_CONTAINS(enabled_modules, '\"pos\"') AND %s",
            $usedPos,
        ));
    }

    public function down(Schema $schema): void
    {
        // Companies whose list is back to the default set return to NULL.
        $default = self::DEFAULT_MODULES;
        sort($default);

        $rows = $this->connection->fetchAllAssociative(
            "SELECT id, enabled_modules FROM company WHERE enabled_modules IS NOT NULL AND JSON_CONTAINS(enabled_modules, '\"pos\"')"
        );
        foreach ($rows as $row) {
            $modules = array_values(array_filter(
                json_decode((string) $row['enabled_modules'], true, 512, JSON_THROW_ON_ERROR),
                static fn ($m) => $m !== 'pos',
            ));
            $sorted = $modules;
            sort($sorted);
            $this->addSql(
                'UPDATE company SET enabled_modules = ? WHERE id = ?',
                [$sorted === $default ? null : json_encode($modules, JSON_THROW_ON_ERROR), $row['id']],
            );
        }
    }
}
