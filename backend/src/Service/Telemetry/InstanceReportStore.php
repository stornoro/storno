<?php

namespace App\Service\Telemetry;

use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/** Writes validated instance reports. No client address is stored. */
class InstanceReportStore
{
    public function __construct(private readonly Connection $connection) {}

    /** SHA-256 of the instance token, or null for an instance never seen. */
    public function findTokenHash(string $instanceId): ?string
    {
        $hash = $this->connection->fetchOne('SELECT token_hash FROM telemetry_instance WHERE instance_id = :id', ['id' => $instanceId]);

        return $hash === false ? null : (string) $hash;
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return bool false when the instance id was registered meanwhile by another request
     */
    public function create(array $report, string $tokenHash, bool $verified, ?\DateTimeImmutable $now = null): bool
    {
        $stamp = ($now ?? new \DateTimeImmutable())->format('Y-m-d H:i:s');

        $created = (int) $this->connection->executeStatement(
            'INSERT IGNORE INTO telemetry_instance (id, instance_id, first_seen_at, last_seen_at, version, edition, php_version, counts, token_hash, verified)
             VALUES (:id, :instanceId, :now, :now, :version, :edition, :phpVersion, :counts, :tokenHash, :verified)',
            [
                'id' => Uuid::v7()->toRfc4122(),
                'instanceId' => $report['instanceId'],
                'now' => $stamp,
                'version' => $report['version'],
                'edition' => $report['edition'],
                'phpVersion' => $report['phpVersion'],
                'counts' => json_encode($report['counts'], JSON_THROW_ON_ERROR),
                'tokenHash' => $tokenHash,
                'verified' => (int) $verified,
            ],
        );
        if ($created === 0) {
            return false;
        }

        $this->storeDay($report);

        return true;
    }

    /** @param array<string, mixed> $report */
    public function update(array $report, bool $verified, ?\DateTimeImmutable $now = null): void
    {
        $this->connection->executeStatement(
            'UPDATE telemetry_instance SET last_seen_at = :now, version = :version, edition = :edition, php_version = :phpVersion,
                counts = :counts, verified = GREATEST(verified, :verified) WHERE instance_id = :instanceId',
            [
                'now' => ($now ?? new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'instanceId' => $report['instanceId'],
                'version' => $report['version'],
                'edition' => $report['edition'],
                'phpVersion' => $report['phpVersion'],
                'counts' => json_encode($report['counts'], JSON_THROW_ON_ERROR),
                'verified' => (int) $verified,
            ],
        );

        $this->storeDay($report);
    }

    /** @param array<string, mixed> $report */
    private function storeDay(array $report): void
    {
        // An upsert, so a second report for the same day replaces the first.
        $this->connection->executeStatement(
            'INSERT INTO telemetry_instance_day (id, instance_id, day, events, platforms)
             VALUES (:id, :instanceId, :day, :events, :platforms)
             ON DUPLICATE KEY UPDATE events = VALUES(events), platforms = VALUES(platforms)',
            [
                'id' => Uuid::v7()->toRfc4122(),
                'instanceId' => $report['instanceId'],
                'day' => $report['day']->format('Y-m-d'),
                'events' => json_encode((object) $report['events'], JSON_THROW_ON_ERROR),
                'platforms' => json_encode((object) $report['platforms'], JSON_THROW_ON_ERROR),
            ],
        );
    }
}
