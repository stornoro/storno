<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Declaration filing queue for the agent: submit_attempts, next_attempt_at and the queue index';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tax_declaration ADD submit_attempts INT DEFAULT 0 NOT NULL, ADD next_attempt_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\'');
        $this->addSql('CREATE INDEX idx_declaration_queue ON tax_declaration (company_id, status, next_attempt_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_declaration_queue ON tax_declaration');
        $this->addSql('ALTER TABLE tax_declaration DROP submit_attempts, DROP next_attempt_at');
    }
}
