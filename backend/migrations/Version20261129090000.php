<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Insights: item identity on invoice lines, per-partner and per-item monthly summary tables, partner indexes on invoices. Search: indexes on the invoice number and on the number written backwards';
    }

    public function isTransactional(): bool
    {
        // DDL commits implicitly on MySQL, so a wrapping transaction only adds noise.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE line_item (hash CHAR(32) NOT NULL, company_id CHAR(36) NOT NULL, scope VARCHAR(60) NOT NULL, unit VARCHAR(20) NOT NULL, name VARCHAR(255) NOT NULL, created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX idx_line_item_company_name (company_id, name), PRIMARY KEY(hash)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE party_month_stats (company_id CHAR(36) NOT NULL, party_type VARCHAR(10) NOT NULL, party_id VARCHAR(36) NOT NULL, month DATE NOT NULL COMMENT \'(DC2Type:date_immutable)\', invoice_count INT NOT NULL, net_ron NUMERIC(18, 2) NOT NULL, vat_ron NUMERIC(18, 2) NOT NULL, total_ron NUMERIC(18, 2) NOT NULL, late_days_sum INT NOT NULL, late_count INT NOT NULL, updated_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX idx_party_month_company_net (company_id, party_type, month, net_ron), PRIMARY KEY(company_id, party_type, party_id, month)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE item_month_stats (company_id CHAR(36) NOT NULL, party_type VARCHAR(10) NOT NULL, party_id VARCHAR(36) NOT NULL, item_hash CHAR(32) NOT NULL, month DATE NOT NULL COMMENT \'(DC2Type:date_immutable)\', currency VARCHAR(3) NOT NULL, quantity NUMERIC(18, 4) NOT NULL, net NUMERIC(18, 2) NOT NULL, net_ron NUMERIC(18, 2) NOT NULL, line_count INT NOT NULL, invoice_count INT NOT NULL, INDEX idx_item_month_company_net (company_id, party_type, month, net_ron), INDEX idx_item_month_item (item_hash, month), PRIMARY KEY(company_id, party_type, party_id, item_hash, month, currency)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        // Nullable columns at the end of the row are added without rebuilding the table.
        $this->addSql('ALTER TABLE invoice_line ADD item_hash CHAR(32) DEFAULT NULL, ADD period_from DATE DEFAULT NULL COMMENT \'(DC2Type:date_immutable)\', ADD period_to DATE DEFAULT NULL COMMENT \'(DC2Type:date_immutable)\', ALGORITHM=INSTANT');
        // Index builds are in-place and non-locking on InnoDB, so writes continue during the migration.
        $this->addSql('ALTER TABLE invoice_line ADD INDEX idx_invoice_line_item (item_hash, period_from), ALGORITHM=INPLACE, LOCK=NONE');
        $this->addSql('ALTER TABLE invoice ADD number_reversed VARCHAR(40) DEFAULT NULL, ALGORITHM=INSTANT');
        // The number written backwards, so a search for the end of a number can use an index.
        $this->addSql('UPDATE invoice SET number_reversed = LEFT(REVERSE(number), 40) WHERE number IS NOT NULL');
        $this->addSql('ALTER TABLE invoice ADD INDEX idx_invoice_company_number (company_id, number), ADD INDEX idx_invoice_company_number_reversed (company_id, number_reversed), ALGORITHM=INPLACE, LOCK=NONE');
        $this->addSql('ALTER TABLE invoice ADD INDEX idx_invoice_company_client_issue (company_id, client_id, issue_date), ADD INDEX idx_invoice_company_supplier_issue (company_id, supplier_id, issue_date), ADD INDEX idx_invoice_client_open (client_id, paid_at, due_date), ADD INDEX idx_invoice_supplier_open (supplier_id, paid_at, due_date), ALGORITHM=INPLACE, LOCK=NONE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE invoice DROP INDEX idx_invoice_company_client_issue, DROP INDEX idx_invoice_company_supplier_issue, DROP INDEX idx_invoice_client_open, DROP INDEX idx_invoice_supplier_open, ALGORITHM=INPLACE, LOCK=NONE');
        $this->addSql('ALTER TABLE invoice DROP INDEX idx_invoice_company_number, DROP INDEX idx_invoice_company_number_reversed, ALGORITHM=INPLACE, LOCK=NONE');
        $this->addSql('ALTER TABLE invoice DROP number_reversed');
        $this->addSql('ALTER TABLE invoice_line DROP INDEX idx_invoice_line_item, ALGORITHM=INPLACE, LOCK=NONE');
        $this->addSql('ALTER TABLE invoice_line DROP item_hash, DROP period_from, DROP period_to');
        $this->addSql('DROP TABLE item_month_stats');
        $this->addSql('DROP TABLE party_month_stats');
        $this->addSql('DROP TABLE line_item');
    }
}
