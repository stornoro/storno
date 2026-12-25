<?php

declare(strict_types=1);

namespace App\Service\ApiUsage;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Routing\RouterInterface;

/**
 * Reads the hourly API usage counters for the super admin: traffic per route, channel and
 * status, the callers behind it, and the callers whose numbers look like abuse.
 */
class ApiUsageReport
{
    public const DEFAULT_HOURS = 24;
    public const MAX_HOURS = 24 * 90;
    /** Longer windows are charted per day. */
    public const HOURLY_SERIES_MAX_HOURS = 72;

    public const FLAG_RATE_LIMITED = 'rate_limited';
    public const FLAG_AUTH_FAILURES = 'auth_failures';
    public const FLAG_ERROR_RATE = 'error_rate';
    public const FLAG_HIGH_VOLUME = 'high_volume';

    /** 401/403 answers in the window before a caller is flagged. */
    public const AUTH_FAILURES_THRESHOLD = 20;
    /** Share of 4xx/5xx answers that flags a caller, once it has made ERROR_RATE_MIN_HITS requests. */
    public const ERROR_RATE_THRESHOLD = 0.5;
    public const ERROR_RATE_MIN_HITS = 50;
    /** Requests in a single hour (50 a minute, sustained) that flag a caller. */
    public const HIGH_VOLUME_PER_HOUR = 3000;

    private const ACTOR_SCAN_LIMIT = 1000;

    public function __construct(
        private readonly Connection $connection,
        private readonly RouterInterface $router,
    ) {}

    public static function clampHours(int $hours): int
    {
        return min(max($hours, 1), self::MAX_HOURS);
    }

    /** @return array<string, mixed> */
    public function overview(int $hours, int $routeLimit = 50, ?string $channel = null): array
    {
        [$from, $to] = $this->window($hours);
        $params = ['from' => $from->format('Y-m-d H:i:s')];
        $channelSql = '';
        if ($channel !== null) {
            $channelSql = ' AND channel = :channel';
            $params['channel'] = $channel;
        }

        $totals = $this->connection->fetchAssociative(
            'SELECT COALESCE(SUM(hits), 0) hits, COALESCE(SUM(client_errors), 0) client_errors,
                    COALESCE(SUM(denied), 0) denied, COALESCE(SUM(throttled), 0) throttled,
                    COALESCE(SUM(server_errors), 0) server_errors, COALESCE(SUM(total_ms), 0) total_ms
             FROM api_usage_actor_hour WHERE bucket >= :from' . $channelSql,
            $params,
        ) ?: [];

        $callers = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT actor_type, COUNT(DISTINCT actor_id) n FROM api_usage_actor_hour
             WHERE bucket >= :from' . $channelSql . ' GROUP BY actor_type',
            $params,
        ) as $row) {
            $callers[$row['actor_type']] = (int) $row['n'];
        }

        $channels = array_map(fn (array $r): array => [
            'channel' => $r['channel'],
            'hits' => (int) $r['hits'],
            'errors' => (int) $r['client_errors'] + (int) $r['server_errors'],
            'avgMs' => $this->avg($r['total_ms'], $r['hits']),
        ], $this->connection->fetchAllAssociative(
            'SELECT channel, SUM(hits) hits, SUM(client_errors) client_errors, SUM(server_errors) server_errors, SUM(total_ms) total_ms
             FROM api_usage_actor_hour WHERE bucket >= :from' . $channelSql . ' GROUP BY channel ORDER BY hits DESC',
            $params,
        ));

        $statuses = array_map(fn (array $r): array => [
            'status' => (int) $r['status'],
            'hits' => (int) $r['hits'],
        ], $this->connection->fetchAllAssociative(
            'SELECT status, SUM(hits) hits FROM api_usage_route_hour
             WHERE bucket >= :from' . $channelSql . ' GROUP BY status ORDER BY hits DESC',
            $params,
        ));

        $hits = (int) ($totals['hits'] ?? 0);

        return [
            'hours' => $hours,
            'from' => $from->format(\DATE_ATOM),
            'to' => $to->format(\DATE_ATOM),
            'channel' => $channel,
            'totals' => [
                'hits' => $hits,
                'clientErrors' => (int) ($totals['client_errors'] ?? 0),
                'serverErrors' => (int) ($totals['server_errors'] ?? 0),
                'denied' => (int) ($totals['denied'] ?? 0),
                'throttled' => (int) ($totals['throttled'] ?? 0),
                'avgMs' => $this->avg($totals['total_ms'] ?? 0, $hits),
                'apiKeys' => $callers[ApiUsageRecorder::ACTOR_API_KEY] ?? 0,
                'oauthClients' => $callers[ApiUsageRecorder::ACTOR_OAUTH] ?? 0,
                'users' => $callers[ApiUsageRecorder::ACTOR_USER] ?? 0,
                'anonymousIps' => $callers[ApiUsageRecorder::ACTOR_IP] ?? 0,
            ],
            'channels' => $channels,
            'statuses' => $statuses,
            'series' => $this->series($from, $to, $hours, $channelSql, $params),
            'routes' => $this->routes($channelSql, $params, $routeLimit, $hits),
        ];
    }

    /**
     * Callers in the window, the flagged ones first.
     *
     * @return list<array<string, mixed>>
     */
    public function actors(int $hours, ?string $type = null, bool $flaggedOnly = false, int $limit = 50, ?string $actorId = null): array
    {
        [$from] = $this->window($hours);
        $params = ['from' => $from->format('Y-m-d H:i:s')];
        $where = '';
        if ($type !== null) {
            $where .= ' AND actor_type = :type';
            $params['type'] = $type;
        }
        if ($actorId !== null) {
            $where .= ' AND actor_id = :actor';
            $params['actor'] = $actorId;
        }

        // Flagged callers are not always the busiest ones: rank the scan by trouble when only they are wanted.
        $order = $flaggedOnly
            ? '(SUM(denied) + SUM(throttled) + SUM(server_errors) + SUM(client_errors)) DESC, SUM(hits) DESC'
            : 'SUM(hits) DESC';

        $rows = $this->connection->fetchAllAssociative(
            'SELECT actor_type, actor_id, GROUP_CONCAT(DISTINCT channel ORDER BY channel) channels,
                    SUM(hits) hits, SUM(client_errors) client_errors, SUM(denied) denied, SUM(throttled) throttled,
                    SUM(server_errors) server_errors, SUM(total_ms) total_ms, MAX(hits) peak_hour_hits,
                    MAX(last_seen_at) last_seen_at,
                    SUBSTRING_INDEX(GROUP_CONCAT(last_ip ORDER BY last_seen_at DESC), \',\', 1) last_ip
             FROM api_usage_actor_hour
             WHERE bucket >= :from' . $where . '
             GROUP BY actor_type, actor_id
             ORDER BY ' . $order . '
             LIMIT ' . self::ACTOR_SCAN_LIMIT,
            $params,
        );

        $actors = [];
        foreach ($rows as $r) {
            $hits = (int) $r['hits'];
            $clientErrors = (int) $r['client_errors'];
            $serverErrors = (int) $r['server_errors'];
            $denied = (int) $r['denied'];
            $throttled = (int) $r['throttled'];
            $peak = (int) $r['peak_hour_hits'];

            $flags = [];
            if ($throttled > 0) {
                $flags[] = self::FLAG_RATE_LIMITED;
            }
            if ($denied >= self::AUTH_FAILURES_THRESHOLD) {
                $flags[] = self::FLAG_AUTH_FAILURES;
            }
            if ($hits >= self::ERROR_RATE_MIN_HITS && ($clientErrors + $serverErrors) / $hits >= self::ERROR_RATE_THRESHOLD) {
                $flags[] = self::FLAG_ERROR_RATE;
            }
            if ($peak >= self::HIGH_VOLUME_PER_HOUR) {
                $flags[] = self::FLAG_HIGH_VOLUME;
            }
            if ($flaggedOnly && $flags === []) {
                continue;
            }

            $actors[] = [
                'type' => $r['actor_type'],
                'id' => $r['actor_id'],
                'channels' => $r['channels'] !== null ? explode(',', (string) $r['channels']) : [],
                'hits' => $hits,
                'clientErrors' => $clientErrors,
                'serverErrors' => $serverErrors,
                'denied' => $denied,
                'throttled' => $throttled,
                'avgMs' => $this->avg($r['total_ms'], $hits),
                'peakHourHits' => $peak,
                'lastSeenAt' => $this->iso($r['last_seen_at']),
                'lastIp' => $r['last_ip'] !== null && $r['last_ip'] !== '' ? $r['last_ip'] : null,
                'flags' => $flags,
            ];
        }

        usort($actors, static fn (array $a, array $b): int => [count($b['flags']) > 0, $b['hits']] <=> [count($a['flags']) > 0, $a['hits']]);
        $actors = array_slice($actors, 0, max(1, $limit));

        return $this->withLabels($actors);
    }

    /**
     * One API key or OAuth client: its totals and the routes it calls.
     *
     * @return array<string, mixed>
     */
    public function credential(string $id, int $hours): array
    {
        return $this->detail(null, $id, $hours);
    }

    /**
     * One caller of any type (API key, OAuth client, user, anonymous IP): its totals and the
     * routes it calls. Routes of users and IPs are counted from 2.7.99 on.
     *
     * @return array<string, mixed>
     */
    public function actor(string $type, string $id, int $hours): array
    {
        return $this->detail($type, $id, $hours);
    }

    /** @return array<string, mixed> */
    private function detail(?string $type, string $id, int $hours): array
    {
        [$from, $to] = $this->window($hours);
        $actor = $this->actors($hours, $type, false, 1, $id)[0] ?? null;
        if ($actor === null) {
            // No traffic in the window: still say who it is.
            $actor = $this->withLabels([[
                'type' => $type ?? ApiUsageRecorder::ACTOR_API_KEY, 'id' => $id, 'channels' => [], 'hits' => 0, 'clientErrors' => 0,
                'serverErrors' => 0, 'denied' => 0, 'throttled' => 0, 'avgMs' => 0, 'peakHourHits' => 0,
                'lastSeenAt' => null, 'lastIp' => null, 'flags' => [],
            ]])[0];
            if ($type === null && $actor['label'] === null) {
                $actor = $this->withLabels([['type' => ApiUsageRecorder::ACTOR_OAUTH, 'id' => $id, 'channels' => [], 'hits' => 0,
                    'clientErrors' => 0, 'serverErrors' => 0, 'denied' => 0, 'throttled' => 0, 'avgMs' => 0, 'peakHourHits' => 0,
                    'lastSeenAt' => null, 'lastIp' => null, 'flags' => []]])[0];
            }
        }

        $params = ['from' => $from->format('Y-m-d H:i:s'), 'credential' => $id];
        $sql = ' AND credential = :credential';

        return [
            'hours' => $hours,
            'from' => $from->format(\DATE_ATOM),
            'to' => $to->format(\DATE_ATOM),
            'actor' => $actor,
            'series' => $this->series($from, $to, $hours, $sql, $params, 'api_usage_route_hour'),
            'routes' => $this->routes($sql, $params, 200, (int) $actor['hits']),
        ];
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} first bucket of the window, now */
    private function window(int $hours): array
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $from = $now->setTime((int) $now->format('H'), 0)->modify('-' . ($hours - 1) . ' hours');

        return [$from, $now];
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array{bucket: string, hits: int, errors: int}>
     */
    private function series(\DateTimeImmutable $from, \DateTimeImmutable $to, int $hours, string $extraSql, array $params, string $table = 'api_usage_actor_hour'): array
    {
        $daily = $hours > self::HOURLY_SERIES_MAX_HOURS;
        $format = $daily ? 'Y-m-d 00:00:00' : 'Y-m-d H:00:00';
        $errors = $table === 'api_usage_actor_hour'
            ? 'SUM(client_errors) + SUM(server_errors)'
            : 'SUM(CASE WHEN status >= 400 THEN hits ELSE 0 END)';

        $byBucket = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT bucket, SUM(hits) hits, ' . $errors . ' errors FROM ' . $table . '
             WHERE bucket >= :from' . $extraSql . ' GROUP BY bucket',
            $params,
        ) as $row) {
            $key = (new \DateTimeImmutable((string) $row['bucket'], new \DateTimeZone('UTC')))->format($format);
            $byBucket[$key]['hits'] = ($byBucket[$key]['hits'] ?? 0) + (int) $row['hits'];
            $byBucket[$key]['errors'] = ($byBucket[$key]['errors'] ?? 0) + (int) $row['errors'];
        }

        $series = [];
        $cursor = $daily ? $from->setTime(0, 0) : $from;
        $step = $daily ? '+1 day' : '+1 hour';
        while ($cursor <= $to) {
            $key = $cursor->format($format);
            $series[] = [
                'bucket' => $cursor->format(\DATE_ATOM),
                'hits' => $byBucket[$key]['hits'] ?? 0,
                'errors' => $byBucket[$key]['errors'] ?? 0,
            ];
            $cursor = $cursor->modify($step);
        }

        return $series;
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function routes(string $extraSql, array $params, int $limit, int $totalHits): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT route, method, SUM(hits) hits, SUM(total_ms) total_ms,
                    SUM(CASE WHEN status >= 400 AND status < 500 THEN hits ELSE 0 END) client_errors,
                    SUM(CASE WHEN status >= 500 THEN hits ELSE 0 END) server_errors,
                    SUM(CASE WHEN status = 429 THEN hits ELSE 0 END) throttled
             FROM api_usage_route_hour
             WHERE bucket >= :from' . $extraSql . '
             GROUP BY route, method
             ORDER BY hits DESC
             LIMIT ' . max(1, min($limit, 500)),
            $params,
        );

        $collection = $rows !== [] ? $this->router->getRouteCollection() : null;

        return array_map(function (array $r) use ($collection, $totalHits): array {
            $hits = (int) $r['hits'];

            return [
                'route' => $r['route'],
                'path' => $collection?->get((string) $r['route'])?->getPath(),
                'method' => $r['method'],
                'hits' => $hits,
                'share' => $totalHits > 0 ? round($hits / $totalHits, 4) : 0.0,
                'clientErrors' => (int) $r['client_errors'],
                'serverErrors' => (int) $r['server_errors'],
                'throttled' => (int) $r['throttled'],
                'avgMs' => $this->avg($r['total_ms'], $hits),
            ];
        }, $rows);
    }

    /**
     * Adds who each caller is: key name and prefix, OAuth client name, user e-mail, organization.
     *
     * @param list<array<string, mixed>> $actors
     * @return list<array<string, mixed>>
     */
    private function withLabels(array $actors): array
    {
        $ids = [ApiUsageRecorder::ACTOR_API_KEY => [], ApiUsageRecorder::ACTOR_OAUTH => [], ApiUsageRecorder::ACTOR_USER => []];
        foreach ($actors as $a) {
            if (isset($ids[$a['type']])) {
                $ids[$a['type']][] = $a['id'];
            }
        }

        $keys = $ids[ApiUsageRecorder::ACTOR_API_KEY] === [] ? [] : $this->connection->fetchAllAssociativeIndexed(
            'SELECT t.id, t.name, t.token_prefix, t.revoked_at, u.id user_id, u.email, o.id organization_id, o.name organization_name
             FROM api_token t LEFT JOIN `user` u ON u.id = t.user_id LEFT JOIN organization o ON o.id = t.organization_id
             WHERE t.id IN (:ids)',
            ['ids' => $ids[ApiUsageRecorder::ACTOR_API_KEY]],
            ['ids' => ArrayParameterType::STRING],
        );
        $clients = $ids[ApiUsageRecorder::ACTOR_OAUTH] === [] ? [] : $this->connection->fetchAllAssociativeIndexed(
            'SELECT c.id, c.name, c.client_id, c.revoked_at, o.id organization_id, o.name organization_name
             FROM oauth2_client c LEFT JOIN organization o ON o.id = c.organization_id
             WHERE c.id IN (:ids)',
            ['ids' => $ids[ApiUsageRecorder::ACTOR_OAUTH]],
            ['ids' => ArrayParameterType::STRING],
        );
        $users = $ids[ApiUsageRecorder::ACTOR_USER] === [] ? [] : $this->connection->fetchAllAssociativeIndexed(
            'SELECT u.id, u.email, u.first_name, u.last_name FROM `user` u WHERE u.id IN (:ids)',
            ['ids' => $ids[ApiUsageRecorder::ACTOR_USER]],
            ['ids' => ArrayParameterType::STRING],
        );

        foreach ($actors as &$a) {
            $a += ['label' => null, 'detail' => null, 'user' => null, 'organization' => null, 'revoked' => false];
            $row = match ($a['type']) {
                ApiUsageRecorder::ACTOR_API_KEY => $keys[$a['id']] ?? null,
                ApiUsageRecorder::ACTOR_OAUTH => $clients[$a['id']] ?? null,
                ApiUsageRecorder::ACTOR_USER => $users[$a['id']] ?? null,
                default => null,
            };

            if ($a['type'] === ApiUsageRecorder::ACTOR_IP) {
                $a['label'] = $a['id'];
                continue;
            }
            if ($row === null) {
                // Deleted since: the counters outlive the key, the client or the account.
                continue;
            }

            if ($a['type'] === ApiUsageRecorder::ACTOR_API_KEY) {
                $a['label'] = $row['name'] ?: $row['token_prefix'];
                $a['detail'] = $row['token_prefix'];
                $a['revoked'] = $row['revoked_at'] !== null;
                $a['user'] = $row['user_id'] !== null ? ['id' => $row['user_id'], 'email' => $row['email']] : null;
            } elseif ($a['type'] === ApiUsageRecorder::ACTOR_OAUTH) {
                $a['label'] = $row['name'] ?: $row['client_id'];
                $a['detail'] = $row['client_id'];
                $a['revoked'] = $row['revoked_at'] !== null;
            } else {
                $name = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
                $a['label'] = $row['email'];
                $a['detail'] = $name !== '' ? $name : null;
                $a['user'] = ['id' => $a['id'], 'email' => $row['email']];
            }
            if (($row['organization_id'] ?? null) !== null) {
                $a['organization'] = ['id' => $row['organization_id'], 'name' => $row['organization_name']];
            }
        }
        unset($a);

        return $actors;
    }

    private function avg(mixed $totalMs, mixed $hits): int
    {
        return (int) $hits > 0 ? (int) round((int) $totalMs / (int) $hits) : 0;
    }

    private function iso(mixed $value): ?string
    {
        return $value === null ? null : (new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC')))->format(\DATE_ATOM);
    }
}
