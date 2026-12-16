<?php

declare(strict_types=1);

namespace App\Service\Product\Ai;

use Doctrine\DBAL\Connection;

/**
 * The time of the last finished AI product pass per company (table product_ai_run), and the
 * companies with products changed after it.
 */
class ProductAiRunStore
{
    public function __construct(private readonly Connection $conn)
    {
    }

    public function lastRun(string $companyId): ?\DateTimeImmutable
    {
        $at = $this->conn->fetchOne('SELECT last_run_at FROM product_ai_run WHERE company_id = :c', ['c' => $companyId]);

        return $at === false || $at === null ? null : new \DateTimeImmutable((string) $at);
    }

    /** Records a finished run. $at is when its export started, so a change made during the run is taken next time. */
    public function markRun(string $companyId, \DateTimeImmutable $at): void
    {
        $this->conn->executeStatement(
            'INSERT INTO product_ai_run (company_id, last_run_at) VALUES (:c, :at) ON DUPLICATE KEY UPDATE last_run_at = :at',
            ['c' => $companyId, 'at' => $at->format('Y-m-d H:i:s')],
        );
    }

    /**
     * Companies (not deleted) with an active product created or changed after their last run, or
     * never run, ordered by id. "Changed" is ProductAiExporter::CHANGED_SQL.
     *
     * @return list<string>
     */
    public function pendingCompanies(): array
    {
        return array_map('strval', $this->conn->fetchFirstColumn(
            'SELECT c.id FROM company c LEFT JOIN product_ai_run r ON r.company_id = c.id
             WHERE c.deleted_at IS NULL AND EXISTS(SELECT 1 FROM product p WHERE p.company_id = c.id AND p.deleted_at IS NULL AND p.is_active = 1
                          AND (r.last_run_at IS NULL OR p.created_at >= r.last_run_at OR p.updated_at >= r.last_run_at
                               OR EXISTS(SELECT 1 FROM product_alias a WHERE a.product_id = p.id AND a.last_seen_at >= r.last_run_at)))
             ORDER BY c.id',
        ));
    }
}
