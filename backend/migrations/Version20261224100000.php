<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'API usage: hourly request counters per route and per caller';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE api_usage_route_hour (id CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)', bucket DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', route VARCHAR(120) NOT NULL, method VARCHAR(8) NOT NULL, channel VARCHAR(12) NOT NULL, credential VARCHAR(36) DEFAULT '' NOT NULL, status SMALLINT NOT NULL, hits INT DEFAULT 0 NOT NULL, total_ms BIGINT DEFAULT 0 NOT NULL, UNIQUE INDEX uniq_api_usage_route_hour (bucket, route, method, channel, credential, status), INDEX idx_api_usage_route_credential (credential, bucket), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql("CREATE TABLE api_usage_actor_hour (id CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)', bucket DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', actor_type VARCHAR(12) NOT NULL, actor_id VARCHAR(45) NOT NULL, channel VARCHAR(12) NOT NULL, hits INT DEFAULT 0 NOT NULL, client_errors INT DEFAULT 0 NOT NULL, denied INT DEFAULT 0 NOT NULL, throttled INT DEFAULT 0 NOT NULL, server_errors INT DEFAULT 0 NOT NULL, total_ms BIGINT DEFAULT 0 NOT NULL, last_ip VARCHAR(45) DEFAULT NULL, last_seen_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', UNIQUE INDEX uniq_api_usage_actor_hour (bucket, actor_type, actor_id, channel), INDEX idx_api_usage_actor (actor_type, actor_id, bucket), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE api_usage_actor_hour');
        $this->addSql('DROP TABLE api_usage_route_hour');
    }
}
