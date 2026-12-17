<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remote signing: agents registered for signing from another device, sign requests and their documents';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE remote_signing_agent (id CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)', user_id CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)', organization_id CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)', api_token_id CHAR(36) DEFAULT NULL COMMENT '(DC2Type:uuid)', name VARCHAR(120) NOT NULL, platform VARCHAR(20) NOT NULL, version VARCHAR(20) DEFAULT NULL, public_key VARCHAR(64) NOT NULL, locked TINYINT(1) NOT NULL, token_present TINYINT(1) NOT NULL, certificates JSON NOT NULL COMMENT '(DC2Type:json)', last_seen_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', revoked_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', INDEX IDX_976C6E56A76ED395 (user_id), INDEX IDX_976C6E5632C8A3DE (organization_id), INDEX IDX_976C6E5692E52D36 (api_token_id), INDEX idx_rsa_user (user_id, revoked_at), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql("CREATE TABLE remote_sign_request (id CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)', agent_id CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)', user_id CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)', company_id CHAR(36) DEFAULT NULL COMMENT '(DC2Type:uuid)', certificate_id VARCHAR(128) NOT NULL, sealed LONGTEXT DEFAULT NULL, placement JSON DEFAULT NULL COMMENT '(DC2Type:json)', visible TINYINT(1) NOT NULL, state VARCHAR(16) NOT NULL, failure VARCHAR(32) DEFAULT NULL, message VARCHAR(500) DEFAULT NULL, client_ip VARCHAR(45) DEFAULT NULL, client_user_agent VARCHAR(500) DEFAULT NULL, created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', expires_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', claimed_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', finished_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', INDEX IDX_5C3D6A7C3414710B (agent_id), INDEX IDX_5C3D6A7CA76ED395 (user_id), INDEX IDX_5C3D6A7C979B1AD6 (company_id), INDEX idx_rsr_agent_state (agent_id, state, created_at), INDEX idx_rsr_user_created (user_id, created_at), INDEX idx_rsr_state_expires (state, expires_at), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql("CREATE TABLE remote_sign_document (id CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)', request_id CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)', position INT NOT NULL, name VARCHAR(255) NOT NULL, sha256 VARCHAR(64) NOT NULL, size INT NOT NULL, input_path VARCHAR(500) DEFAULT NULL, signed_path VARCHAR(500) DEFAULT NULL, signed_sha256 VARCHAR(64) DEFAULT NULL, signed_size INT DEFAULT NULL, outcome VARCHAR(16) DEFAULT NULL, message VARCHAR(500) DEFAULT NULL, created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', INDEX IDX_E10D9351427EB8A5 (request_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql("ALTER TABLE remote_sign_request ADD CONSTRAINT FK_5C3D6A7C3414710B FOREIGN KEY (agent_id) REFERENCES remote_signing_agent (id) ON DELETE CASCADE");
        $this->addSql("ALTER TABLE remote_sign_request ADD CONSTRAINT FK_5C3D6A7CA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE");
        $this->addSql("ALTER TABLE remote_sign_request ADD CONSTRAINT FK_5C3D6A7C979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE SET NULL");
        $this->addSql("ALTER TABLE remote_sign_document ADD CONSTRAINT FK_E10D9351427EB8A5 FOREIGN KEY (request_id) REFERENCES remote_sign_request (id) ON DELETE CASCADE");
        $this->addSql("ALTER TABLE remote_signing_agent ADD CONSTRAINT FK_976C6E56A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE");
        $this->addSql("ALTER TABLE remote_signing_agent ADD CONSTRAINT FK_976C6E5632C8A3DE FOREIGN KEY (organization_id) REFERENCES organization (id) ON DELETE CASCADE");
        $this->addSql("ALTER TABLE remote_signing_agent ADD CONSTRAINT FK_976C6E5692E52D36 FOREIGN KEY (api_token_id) REFERENCES api_token (id) ON DELETE SET NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE remote_sign_document');
        $this->addSql('DROP TABLE remote_sign_request');
        $this->addSql('DROP TABLE remote_signing_agent');
    }
}
