<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'product_alias (the invoice line texts of a product), product_code_claim (automatic code numbers taken) and product.match_key, auto_named, auto_coded_at';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // New and empty, so creating it locks nothing.
        $this->addSql("CREATE TABLE product_alias (id CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)', product_id CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)', company_id CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)', name VARCHAR(255) NOT NULL COLLATE `utf8mb4_bin`, unit_of_measure VARCHAR(20) NOT NULL, match_key VARCHAR(255) DEFAULT NULL, first_seen_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', last_seen_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', origin VARCHAR(10) NOT NULL, locked TINYINT(1) NOT NULL, INDEX IDX_403010C84584665A (product_id), INDEX IDX_403010C8979B1AD6 (company_id), INDEX idx_product_alias_key (company_id, unit_of_measure, match_key), UNIQUE INDEX uniq_product_alias_name (company_id, name, unit_of_measure), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql('ALTER TABLE product_alias ADD CONSTRAINT FK_403010C84584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_alias ADD CONSTRAINT FK_403010C8979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE');

        $this->addSql("CREATE TABLE product_code_claim (company_id CHAR(36) NOT NULL, code VARCHAR(50) NOT NULL, claimed_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', PRIMARY KEY(company_id, code)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");

        // Three columns at the end of product: instant on MySQL 8, and the old code never reads them.
        $this->addSql("ALTER TABLE product ADD match_key VARCHAR(255) DEFAULT NULL, ADD auto_named TINYINT(1) DEFAULT 0 NOT NULL, ADD auto_coded_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', ALGORITHM=INSTANT");
        // An index cannot be added instantly; INPLACE with LOCK=NONE keeps the table writable while it builds.
        $this->addSql('CREATE INDEX idx_product_match_key ON product (company_id, unit_of_measure, match_key) ALGORITHM=INPLACE LOCK=NONE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_product_match_key ON product');
        $this->addSql('ALTER TABLE product DROP match_key, DROP auto_named, DROP auto_coded_at');
        $this->addSql('DROP TABLE product_code_claim');
        $this->addSql('DROP TABLE product_alias');
    }
}
