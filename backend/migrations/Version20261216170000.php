<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'product_grouping_suggestion (product sets proposed as one product and not merged) and product_ai_run (last AI product pass per company)';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // Two new, empty tables: creating them locks nothing.
        $this->addSql("CREATE TABLE product_grouping_suggestion (id CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)', company_id CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)', set_hash VARCHAR(40) NOT NULL, product_ids LONGTEXT NOT NULL, proposed_name VARCHAR(255) NOT NULL, confidence NUMERIC(4, 3) NOT NULL, reason VARCHAR(500) NOT NULL, not_applied_reason VARCHAR(500) NOT NULL, origin VARCHAR(10) NOT NULL, status VARCHAR(10) NOT NULL, created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', decided_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', INDEX IDX_275B8DB6979B1AD6 (company_id), INDEX idx_product_grouping_suggestion_status (company_id, status), UNIQUE INDEX uniq_product_grouping_suggestion_set (company_id, set_hash), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql('ALTER TABLE product_grouping_suggestion ADD CONSTRAINT FK_275B8DB6979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE');

        $this->addSql("CREATE TABLE product_ai_run (company_id CHAR(36) NOT NULL, last_run_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', PRIMARY KEY(company_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE product_ai_run');
        $this->addSql('DROP TABLE product_grouping_suggestion');
    }
}
