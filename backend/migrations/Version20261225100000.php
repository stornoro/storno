<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'API usage: the route counters keep the caller for users and IPs too (IPv6 needs 45 characters)';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE api_usage_route_hour MODIFY credential VARCHAR(45) DEFAULT '' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM api_usage_route_hour WHERE CHAR_LENGTH(credential) > 36");
        $this->addSql("ALTER TABLE api_usage_route_hour MODIFY credential VARCHAR(36) DEFAULT '' NOT NULL");
    }
}
