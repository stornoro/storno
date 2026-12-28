<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Stripe app: invoice series picked by a Stripe metadata value';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stripe_app_token ADD series_metadata_key VARCHAR(64) DEFAULT NULL, ADD series_map JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stripe_app_token DROP series_metadata_key, DROP series_map');
    }
}
