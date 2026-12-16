<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216143000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'recurring_invoice.last_failed_at and last_failure_reason: the latest failed attempt to issue from a template';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // Two nullable columns at the end of the table: instant on MySQL 8, and the old code keeps
        // working because it never reads or writes them.
        $this->addSql('ALTER TABLE recurring_invoice ADD last_failed_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', ADD last_failure_reason VARCHAR(255) DEFAULT NULL, ALGORITHM=INSTANT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE recurring_invoice DROP last_failed_at, DROP last_failure_reason');
    }
}
