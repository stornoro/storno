<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Service\ApiUsage\ApiUsageRecorder;
use App\Service\ApiUsage\ApiUsageReport;
use Doctrine\DBAL\Connection;

/**
 * API usage counters and the super admin endpoints that read them (/api/v1/admin/api-usage).
 * The test database is shared: every caller used here is invented, counted on its own and
 * removed in tearDown.
 */
final class AdminApiUsageTest extends ApiTestCase
{
    private const ROUTES = [
        '/api/v1/admin/api-usage',
        '/api/v1/admin/api-usage/actors',
        '/api/v1/admin/api-usage/credentials/00000000-0000-7000-8000-000000000000',
        '/api/v1/admin/api-usage/actors/user/00000000-0000-7000-8000-000000000000',
        '/api/v1/admin/api-usage/actors/ip/203.0.113.41',
    ];

    private const PROBE_IP = '203.0.113.41';
    private const NOISY_IP = '203.0.113.42';
    private const OLD_IP = '203.0.113.43';

    /** @var list<string> */
    private array $actorIds = [self::PROBE_IP, self::NOISY_IP, self::OLD_IP];

    protected function tearDown(): void
    {
        $db = $this->db();
        foreach ($this->actorIds as $id) {
            $db->executeStatement('DELETE FROM api_usage_actor_hour WHERE actor_id = :id', ['id' => $id]);
            $db->executeStatement('DELETE FROM api_usage_route_hour WHERE credential = :id', ['id' => $id]);
        }
        $db->executeStatement("DELETE FROM api_usage_route_hour WHERE route = 'usage_test_route'");
        parent::tearDown();
    }

    public function testEveryRouteRequiresAuthentication(): void
    {
        foreach (self::ROUTES as $route) {
            $this->apiGet($route);
            self::assertSame(401, $this->client->getResponse()->getStatusCode(), $route);
        }
    }

    public function testEveryRouteIsForbiddenToANormalUser(): void
    {
        $this->login('user@localhost.com');

        foreach (self::ROUTES as $route) {
            $this->apiGet($route);
            self::assertSame(403, $this->client->getResponse()->getStatusCode(), $route);
        }
    }

    public function testAnApiKeyIsCountedPerRoute(): void
    {
        $this->login();
        $created = $this->apiPost('/api/v1/api-tokens', ['name' => 'Usage test key', 'scopes' => ['client.view']]);
        self::assertResponseStatusCodeSame(201);
        $keyId = $created['id'];
        $this->actorIds[] = $keyId;

        try {
            for ($i = 0; $i < 3; ++$i) {
                $this->client->request('GET', '/api/v1/clients', [], [], [
                    'HTTP_AUTHORIZATION' => $created['token'],
                    'HTTP_ACCEPT' => 'application/json',
                ]);
            }

            $this->login('superadmin@storno.ro');

            $actors = $this->apiGet('/api/v1/admin/api-usage/actors?type=api_key&limit=200');
            self::assertResponseStatusCodeSame(200);
            $row = $this->find($actors['data'], $keyId);
            self::assertNotNull($row, 'the key is listed among the callers');
            self::assertSame(3, $row['hits']);
            self::assertSame('Usage test key', $row['label']);
            self::assertSame(['api_key'], $row['channels']);
            self::assertSame('admin@localhost.com', $row['user']['email']);
            self::assertFalse($row['revoked']);

            $detail = $this->apiGet('/api/v1/admin/api-usage/credentials/' . $keyId);
            self::assertResponseStatusCodeSame(200);
            self::assertSame(3, $detail['actor']['hits']);
            self::assertCount(1, $detail['routes']);
            self::assertSame('GET', $detail['routes'][0]['method']);
            self::assertSame('/api/v1/clients', $detail['routes'][0]['path']);
            self::assertSame(3, $detail['routes'][0]['hits']);
            self::assertSame(3, array_sum(array_column($detail['series'], 'hits')));
        } finally {
            $this->login();
            $this->apiDelete('/api/v1/api-tokens/' . $keyId);
        }
    }

    public function testAnUnauthenticatedRequestIsCountedByIp(): void
    {
        $this->client->request('GET', '/api/v1/no-such-endpoint', [], [], ['REMOTE_ADDR' => self::PROBE_IP]);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());

        $row = $this->db()->fetchAssociative(
            'SELECT actor_type, channel, hits, client_errors, last_ip FROM api_usage_actor_hour WHERE actor_id = :ip',
            ['ip' => self::PROBE_IP],
        );
        self::assertNotFalse($row);
        self::assertSame('ip', $row['actor_type']);
        self::assertSame('anonymous', $row['channel']);
        self::assertSame(1, (int) $row['hits']);
        self::assertSame(1, (int) $row['client_errors']);
        self::assertSame(self::PROBE_IP, $row['last_ip']);
    }

    public function testAnAnonymousIpHasItsRoutes(): void
    {
        $this->client->request('GET', '/api/v1/no-such-endpoint', [], [], ['REMOTE_ADDR' => self::PROBE_IP]);
        $this->client->request('GET', '/api/v1/no-such-endpoint', [], [], ['REMOTE_ADDR' => self::PROBE_IP]);
        $this->client->request('GET', '/api/v1/clients', [], [], ['REMOTE_ADDR' => self::PROBE_IP]);

        $this->login('superadmin@storno.ro');
        $detail = $this->apiGet('/api/v1/admin/api-usage/actors/ip/' . self::PROBE_IP);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('ip', $detail['actor']['type']);
        self::assertSame(self::PROBE_IP, $detail['actor']['label']);
        self::assertSame(3, $detail['actor']['hits']);
        self::assertCount(2, $detail['routes']);
        self::assertSame('_unmatched', $detail['routes'][0]['route']);
        self::assertSame(2, $detail['routes'][0]['hits']);
        self::assertSame('/api/v1/clients', $detail['routes'][1]['path']);
        self::assertSame(1, $detail['routes'][1]['clientErrors']);
        self::assertSame(3, array_sum(array_column($detail['series'], 'hits')));
    }

    public function testASignedInUserHasItsRoutes(): void
    {
        $userId = (string) $this->db()->fetchOne("SELECT id FROM `user` WHERE email = 'user@localhost.com'");
        $this->actorIds[] = $userId;
        $this->db()->executeStatement('DELETE FROM api_usage_actor_hour WHERE actor_id = :id', ['id' => $userId]);
        $this->db()->executeStatement('DELETE FROM api_usage_route_hour WHERE credential = :id', ['id' => $userId]);

        $this->login('user@localhost.com');
        $this->apiGet('/api/v1/me');
        $this->apiGet('/api/v1/me');

        $this->login('superadmin@storno.ro');
        $detail = $this->apiGet('/api/v1/admin/api-usage/actors/user/' . $userId);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('user', $detail['actor']['type']);
        self::assertSame('user@localhost.com', $detail['actor']['label']);
        $me = array_values(array_filter($detail['routes'], static fn (array $r): bool => $r['path'] === '/api/v1/me'));
        self::assertCount(1, $me);
        self::assertSame(2, $me[0]['hits']);
        self::assertSame($detail['actor']['hits'], array_sum(array_column($detail['routes'], 'hits')));
    }

    public function testACallerIdMustMatchItsType(): void
    {
        $this->login('superadmin@storno.ro');
        $this->apiGet('/api/v1/admin/api-usage/actors/user/203.0.113.41');
        self::assertResponseStatusCodeSame(400);
        $this->apiGet('/api/v1/admin/api-usage/actors/ip/00000000-0000-7000-8000-000000000000');
        self::assertResponseStatusCodeSame(400);

        $none = $this->apiGet('/api/v1/admin/api-usage/actors/ip/2001:db8::7');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(0, $none['actor']['hits']);
        self::assertSame([], $none['routes']);
    }

    public function testCallersThatLookLikeAbuseAreFlagged(): void
    {
        $recorder = static::getContainer()->get(ApiUsageRecorder::class);
        for ($i = 0; $i < ApiUsageReport::AUTH_FAILURES_THRESHOLD; ++$i) {
            $recorder->record('usage_test_route', 'POST', ApiUsageRecorder::CHANNEL_ANONYMOUS, ApiUsageRecorder::ACTOR_IP, self::NOISY_IP, 401, 12, self::NOISY_IP);
        }
        $recorder->record('usage_test_route', 'POST', ApiUsageRecorder::CHANNEL_ANONYMOUS, ApiUsageRecorder::ACTOR_IP, self::NOISY_IP, 429, 3, self::NOISY_IP);

        $this->login('superadmin@storno.ro');
        $actors = $this->apiGet('/api/v1/admin/api-usage/actors?type=ip&flagged=1&limit=200');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(ApiUsageReport::AUTH_FAILURES_THRESHOLD, $actors['thresholds']['authFailures']);

        $row = $this->find($actors['data'], self::NOISY_IP);
        self::assertNotNull($row);
        self::assertSame(ApiUsageReport::AUTH_FAILURES_THRESHOLD + 1, $row['hits']);
        self::assertSame(ApiUsageReport::AUTH_FAILURES_THRESHOLD, $row['denied']);
        self::assertSame(1, $row['throttled']);
        self::assertSame(self::NOISY_IP, $row['label']);
        // 21 requests, all refused: under ERROR_RATE_MIN_HITS, so the error-rate flag stays off.
        self::assertSame([ApiUsageReport::FLAG_RATE_LIMITED, ApiUsageReport::FLAG_AUTH_FAILURES], $row['flags']);
        foreach ($actors['data'] as $actor) {
            self::assertNotSame([], $actor['flags'], 'flagged=1 returns flagged callers only');
        }
    }

    public function testOverviewTotalsRoutesAndSeries(): void
    {
        $this->login('superadmin@storno.ro');
        $this->apiGet('/api/v1/admin/api-usage/actors');

        $overview = $this->apiGet('/api/v1/admin/api-usage?hours=24');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(24, $overview['hours']);
        self::assertCount(24, $overview['series']);
        self::assertGreaterThan(0, $overview['totals']['hits']);
        self::assertGreaterThan(0, $overview['totals']['users']);
        self::assertContains('web', array_column($overview['channels'], 'channel'));
        self::assertContains(200, array_column($overview['statuses'], 'status'));
        self::assertContains('/api/v1/admin/api-usage/actors', array_column($overview['routes'], 'path'));

        $week = $this->apiGet('/api/v1/admin/api-usage?hours=168&channel=web&routes=5');
        self::assertResponseStatusCodeSame(200);
        self::assertSame('web', $week['channel']);
        self::assertLessThanOrEqual(8, count($week['series']), 'a week is charted per day');
        self::assertLessThanOrEqual(5, count($week['routes']));

        $this->apiGet('/api/v1/admin/api-usage?channel=fax');
        self::assertResponseStatusCodeSame(400);
        $this->apiGet('/api/v1/admin/api-usage/actors?type=robot');
        self::assertResponseStatusCodeSame(400);
    }

    public function testPurgeRemovesOnlyOldCounters(): void
    {
        $recorder = static::getContainer()->get(ApiUsageRecorder::class);
        $old = new \DateTimeImmutable('-100 days', new \DateTimeZone('UTC'));
        $recorder->record('usage_test_route', 'GET', ApiUsageRecorder::CHANNEL_ANONYMOUS, ApiUsageRecorder::ACTOR_IP, self::OLD_IP, 200, 5, self::OLD_IP, $old);
        $recorder->record('usage_test_route', 'GET', ApiUsageRecorder::CHANNEL_ANONYMOUS, ApiUsageRecorder::ACTOR_IP, self::OLD_IP, 200, 5, self::OLD_IP);

        $cutoff = new \DateTimeImmutable('-90 days', new \DateTimeZone('UTC'));
        self::assertGreaterThanOrEqual(2, $recorder->countBefore($cutoff));
        self::assertGreaterThanOrEqual(2, $recorder->purgeBefore($cutoff));
        self::assertSame(0, $recorder->countBefore($cutoff));

        self::assertSame(1, (int) $this->db()->fetchOne(
            'SELECT COUNT(*) FROM api_usage_actor_hour WHERE actor_id = :ip',
            ['ip' => self::OLD_IP],
        ));
    }

    /** @param list<array<string, mixed>> $actors */
    private function find(array $actors, string $id): ?array
    {
        foreach ($actors as $actor) {
            if ($actor['id'] === $id) {
                return $actor;
            }
        }

        return null;
    }

    private function db(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }
}
