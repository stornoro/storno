<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'organization.extra_seats: paid user seats on top of the plan limit';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // A column with a constant default at the end of the table: instant on MySQL 8, and the
        // old code keeps working because it never reads or writes it.
        $this->addSql('ALTER TABLE organization ADD extra_seats INT DEFAULT 0 NOT NULL, ALGORITHM=INSTANT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE organization DROP extra_seats');
    }
}
