<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Invoices received by a person (persoana fizica) are settled: amount_paid = total, paid on the issue date';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE invoice i
            INNER JOIN company c ON c.id = i.company_id
            SET i.amount_paid = i.total,
                i.paid_at = COALESCE(i.paid_at, CAST(i.issue_date AS DATETIME))
            WHERE c.type = 'individual'
              AND i.direction = 'incoming'
              AND (i.amount_paid <> i.total OR i.paid_at IS NULL)");
    }

    public function down(Schema $schema): void
    {
        // Payments that were never recorded cannot be told apart from the settled ones.
    }
}
