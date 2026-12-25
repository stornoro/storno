<?php

declare(strict_types=1);

namespace App\Service\ApiUsage;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Adds one request to the hourly counters: one upsert on the route table, one on the caller
 * table. Called after the response is sent, so a slow or failed write never reaches the client.
 */
class ApiUsageRecorder
{
    public const CHANNEL_WEB = 'web';
    public const CHANNEL_MOBILE = 'mobile';
    public const CHANNEL_API_KEY = 'api_key';
    public const CHANNEL_OAUTH = 'oauth';
    public const CHANNEL_ANONYMOUS = 'anonymous';

    public const CHANNELS = [
        self::CHANNEL_WEB,
        self::CHANNEL_MOBILE,
        self::CHANNEL_API_KEY,
        self::CHANNEL_OAUTH,
        self::CHANNEL_ANONYMOUS,
    ];

    public const ACTOR_API_KEY = 'api_key';
    public const ACTOR_OAUTH = 'oauth';
    public const ACTOR_USER = 'user';
    public const ACTOR_IP = 'ip';

    public const ACTOR_TYPES = [self::ACTOR_API_KEY, self::ACTOR_OAUTH, self::ACTOR_USER, self::ACTOR_IP];

    public const ROUTE_UNMATCHED = '_unmatched';

    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
    ) {}

    public function record(
        string $route,
        string $method,
        string $channel,
        string $actorType,
        string $actorId,
        int $status,
        int $durationMs,
        ?string $ip,
        ?\DateTimeImmutable $at = null,
    ): void {
        $at ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $at = $at->setTimezone(new \DateTimeZone('UTC'));
        $bucket = $at->format('Y-m-d H:00:00');
        $durationMs = max(0, $durationMs);
        try {
            // A request that died inside a transaction leaves it open: a write here would sit in
            // it and be rolled back with it.
            if ($this->connection->isTransactionActive()) {
                return;
            }

            $this->connection->executeStatement(
                'INSERT INTO api_usage_route_hour (id, bucket, route, method, channel, credential, status, hits, total_ms)
                 VALUES (:id, :bucket, :route, :method, :channel, :credential, :status, 1, :ms)
                 ON DUPLICATE KEY UPDATE hits = hits + 1, total_ms = total_ms + VALUES(total_ms)',
                [
                    'id' => Uuid::v7()->toRfc4122(),
                    'bucket' => $bucket,
                    'route' => mb_substr($route, 0, 120),
                    'method' => substr($method, 0, 8),
                    'channel' => $channel,
                    // Every caller type: key or client id, user id, or the IP of an anonymous request.
                    'credential' => substr($actorId, 0, 45),
                    'status' => $status,
                    'ms' => $durationMs,
                ],
            );

            $this->connection->executeStatement(
                'INSERT INTO api_usage_actor_hour
                    (id, bucket, actor_type, actor_id, channel, hits, client_errors, denied, throttled, server_errors, total_ms, last_ip, last_seen_at)
                 VALUES (:id, :bucket, :type, :actor, :channel, 1, :client, :denied, :throttled, :server, :ms, :ip, :seen)
                 ON DUPLICATE KEY UPDATE
                    hits = hits + 1,
                    client_errors = client_errors + VALUES(client_errors),
                    denied = denied + VALUES(denied),
                    throttled = throttled + VALUES(throttled),
                    server_errors = server_errors + VALUES(server_errors),
                    total_ms = total_ms + VALUES(total_ms),
                    last_ip = COALESCE(VALUES(last_ip), last_ip),
                    last_seen_at = VALUES(last_seen_at)',
                [
                    'id' => Uuid::v7()->toRfc4122(),
                    'bucket' => $bucket,
                    'type' => $actorType,
                    'actor' => substr($actorId, 0, 45),
                    'channel' => $channel,
                    'client' => $status >= 400 && $status < 500 ? 1 : 0,
                    'denied' => $status === 401 || $status === 403 ? 1 : 0,
                    'throttled' => $status === 429 ? 1 : 0,
                    'server' => $status >= 500 ? 1 : 0,
                    'ms' => $durationMs,
                    'ip' => $ip !== null ? substr($ip, 0, 45) : null,
                    'seen' => $at->format('Y-m-d H:i:s'),
                ],
            );
        } catch (\Throwable $e) {
            $this->logger->warning('API usage counter not written: ' . $e->getMessage());
        }
    }

    /** Deletes counters older than the cutoff. Returns the rows removed from both tables. */
    public function purgeBefore(\DateTimeImmutable $cutoff): int
    {
        $before = $cutoff->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:00:00');

        return (int) $this->connection->executeStatement('DELETE FROM api_usage_route_hour WHERE bucket < :b', ['b' => $before])
            + (int) $this->connection->executeStatement('DELETE FROM api_usage_actor_hour WHERE bucket < :b', ['b' => $before]);
    }

    public function countBefore(\DateTimeImmutable $cutoff): int
    {
        $before = $cutoff->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:00:00');

        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM api_usage_route_hour WHERE bucket < :b', ['b' => $before])
            + (int) $this->connection->fetchOne('SELECT COUNT(*) FROM api_usage_actor_hour WHERE bucket < :b', ['b' => $before]);
    }
}
