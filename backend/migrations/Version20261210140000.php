<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Login history keeps the time of a sign-in, admin audit actions fit in audit_log.action, refresh tokens are found by user';
    }

    public function isTransactional(): bool
    {
        // DDL commits implicitly on MySQL, so a wrapping transaction only adds noise.
        return false;
    }

    public function up(Schema $schema): void
    {
        // Nothing wrote to login_history before this release, so the copy this type change needs is instant.
        $this->addSql('ALTER TABLE login_history MODIFY `date` DATETIME NOT NULL');
        $this->addSql('ALTER TABLE login_history ADD INDEX idx_login_history_user_date (user_id, `date`), ALGORITHM=INPLACE, LOCK=NONE');
        // 50 utf8mb4 characters still fit a one-byte length prefix, so the widening is in place.
        $this->addSql('ALTER TABLE audit_log MODIFY action VARCHAR(50) NOT NULL, ALGORITHM=INPLACE, LOCK=NONE');
        $this->addSql('ALTER TABLE refresh_token ADD INDEX idx_refresh_token_username (username), ALGORITHM=INPLACE, LOCK=NONE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE refresh_token DROP INDEX idx_refresh_token_username, ALGORITHM=INPLACE, LOCK=NONE');
        // The admin.* actions added with this release are longer than 20; keep the rows, shorten the name.
        $this->addSql('UPDATE audit_log SET action = LEFT(action, 20) WHERE CHAR_LENGTH(action) > 20');
        $this->addSql('ALTER TABLE audit_log MODIFY action VARCHAR(20) NOT NULL');
        $this->addSql('ALTER TABLE login_history DROP INDEX idx_login_history_user_date, ALGORITHM=INPLACE, LOCK=NONE');
        $this->addSql('ALTER TABLE login_history MODIFY `date` DATE NOT NULL');
    }
}
