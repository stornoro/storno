<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Members limited to chosen companies keep that limit when the companies are deleted';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE organization_membership ADD company_access_restricted TINYINT(1) DEFAULT 0 NOT NULL, ALGORITHM=INPLACE, LOCK=NONE');
        $this->addSql('UPDATE organization_membership om SET om.company_access_restricted = 1 WHERE EXISTS (SELECT 1 FROM membership_allowed_companies mac WHERE mac.organization_membership_id = om.id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE organization_membership DROP company_access_restricted');
    }
}
