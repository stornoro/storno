<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Company: when its users were told that it has no usable ANAF token';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE company ADD anaf_token_missing_notified_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', ALGORITHM=INSTANT");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE company DROP anaf_token_missing_notified_at');
    }
}
