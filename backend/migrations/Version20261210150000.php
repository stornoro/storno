<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A session version on the user, so a password change or reset ends the sessions already open; refresh tokens capped at 30 days';
    }

    public function isTransactional(): bool
    {
        // DDL commits implicitly on MySQL, so a wrapping transaction only adds noise.
        return false;
    }

    public function up(Schema $schema): void
    {
        // The default keeps the code of the previous release working while this one rolls out.
        $this->addSql('ALTER TABLE `user` ADD token_version INT DEFAULT 0 NOT NULL');
        // Sign-ins through 2FA, Google, Apple and passkeys used to get a refresh token valid for decades.
        // Cap those at the 30 days every other sign-in gets, counted from now, so nobody is signed out today.
        $this->addSql('UPDATE refresh_token SET valid = DATE_ADD(NOW(), INTERVAL 30 DAY) WHERE valid > DATE_ADD(NOW(), INTERVAL 30 DAY)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `user` DROP token_version');
    }
}
