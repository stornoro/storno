<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Instance telemetry: app_setting (holds the instance id), telemetry_instance and telemetry_instance_day for the collector';
    }

    public function isTransactional(): bool
    {
        // DDL commits implicitly on MySQL, so a wrapping transaction only adds noise.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE app_setting (setting_key VARCHAR(100) NOT NULL, setting_value LONGTEXT NOT NULL, PRIMARY KEY(setting_key)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE telemetry_instance (id CHAR(36) NOT NULL COMMENT \'(DC2Type:uuid)\', instance_id VARCHAR(36) NOT NULL, first_seen_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', last_seen_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', version VARCHAR(20) NOT NULL, edition VARCHAR(20) NOT NULL, php_version VARCHAR(20) NOT NULL, counts JSON NOT NULL COMMENT \'(DC2Type:json)\', token_hash CHAR(64) NOT NULL, verified TINYINT(1) NOT NULL, UNIQUE INDEX uniq_telemetry_instance_id (instance_id), INDEX idx_telemetry_instance_last_seen (last_seen_at), INDEX idx_telemetry_instance_first_seen (first_seen_at), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE telemetry_instance_day (id CHAR(36) NOT NULL COMMENT \'(DC2Type:uuid)\', instance_id VARCHAR(36) NOT NULL, day DATE NOT NULL COMMENT \'(DC2Type:date_immutable)\', events JSON NOT NULL COMMENT \'(DC2Type:json)\', platforms JSON NOT NULL COMMENT \'(DC2Type:json)\', INDEX idx_telemetry_instance_day_day (day), UNIQUE INDEX uniq_telemetry_instance_day (instance_id, day), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE telemetry_instance_day');
        $this->addSql('DROP TABLE telemetry_instance');
        $this->addSql('DROP TABLE app_setting');
    }
}
