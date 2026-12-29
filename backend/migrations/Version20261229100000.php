<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Document emails: suppression list and the batch id of queued emails';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE email_suppression (id CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)', email VARCHAR(255) NOT NULL, reason VARCHAR(30) NOT NULL, detail VARCHAR(500) DEFAULT NULL, email_log_id CHAR(36) DEFAULT NULL COMMENT '(DC2Type:uuid)', created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', UNIQUE INDEX uniq_email_suppression_email (email), INDEX idx_email_suppression_created (created_at), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql('ALTER TABLE email_log ADD batch_id VARCHAR(36) DEFAULT NULL, ALGORITHM=INPLACE, LOCK=NONE');
        $this->addSql('CREATE INDEX idx_emaillog_batch ON email_log (batch_id) ALGORITHM=INPLACE LOCK=NONE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_emaillog_batch ON email_log');
        $this->addSql('ALTER TABLE email_log DROP batch_id');
        $this->addSql('DROP TABLE email_suppression');
    }
}
