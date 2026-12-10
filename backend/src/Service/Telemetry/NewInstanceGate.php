<?php

namespace App\Service\Telemetry;

use Doctrine\DBAL\Connection;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Caps how many new instances the collector registers, so fake ids cannot flood it. Known
 * instances never pass through here. The client address only lives in the limiter cache.
 */
class NewInstanceGate
{
    /** New instances one client address may register per 24 hours (the telemetry_new_instance limiter reads this). */
    public const MAX_NEW_PER_IP_PER_DAY = 3;

    /** New instances the collector registers per 24 hours in total. */
    public const MAX_NEW_PER_DAY = 500;

    public function __construct(
        private readonly Connection $connection,
        private readonly RateLimiterFactory $telemetryNewInstanceLimiter,
        private readonly int $maxNewPerDay = self::MAX_NEW_PER_DAY,
    ) {}

    /** Takes one slot from the address when it answers true. */
    public function allow(?string $clientIp, ?\DateTimeImmutable $now = null): bool
    {
        $since = ($now ?? new \DateTimeImmutable())->modify('-24 hours')->format('Y-m-d H:i:s');
        $recent = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM telemetry_instance WHERE first_seen_at >= :since', ['since' => $since]);
        if ($recent >= $this->maxNewPerDay) {
            return false;
        }

        return $this->telemetryNewInstanceLimiter->create($clientIp ?? 'unknown')->consume()->isAccepted();
    }
}
