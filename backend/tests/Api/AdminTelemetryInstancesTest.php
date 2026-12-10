<?php

declare(strict_types=1);

namespace App\Tests\Api;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

class AdminTelemetryInstancesTest extends ApiTestCase
{
    private const URI = '/api/v1/admin/telemetry/instances';

    /** @var list<string> */
    private array $instanceIds = [];

    protected function tearDown(): void
    {
        if ($this->instanceIds !== []) {
            foreach (['telemetry_instance', 'telemetry_instance_day'] as $table) {
                $this->db()->executeStatement("DELETE FROM {$table} WHERE instance_id IN (?)", [$this->instanceIds], [ArrayParameterType::STRING]);
            }
        }

        parent::tearDown();
    }

    public function testAnonymousGets401(): void
    {
        $this->client->request('GET', self::URI, [], [], $this->buildHeaders());
        $this->assertResponseStatusCodeSame(401);
    }

    public function testNormalUserGets403(): void
    {
        $this->login('admin@localhost.com');
        $this->client->request('GET', self::URI, [], [], $this->buildHeaders());
        $this->assertResponseStatusCodeSame(403);
    }

    public function testSuperAdminSeesSummaryInstancesAndEvents(): void
    {
        $recent = $this->addInstance('9.9.9', 'licensed', '-1 hour', ['invoice.created' => 4, 'zz.test.only' => 2], verified: true);
        $old = $this->addInstance('9.9.8', 'community', '-20 days', ['zz.test.only' => 3]);
        $fresh = $this->addInstance('9.9.6', 'community', '-2 hours', ['zz.fresh.only' => 50], days: 2);
        $this->addInstance('9.9.7', 'community', '-60 days', ['zz.test.only' => 100], dayOffset: '-60 days');

        $this->login('superadmin@storno.ro');
        $data = $this->apiGet(self::URI);
        $this->assertResponseIsSuccessful();

        $this->assertSame(['summary', 'instances', 'events30d'], array_keys($data));
        $this->assertSame(['total', 'established', 'verified', 'new', 'active7d', 'active30d', 'byVersion', 'byEdition'], array_keys($data['summary']));
        $summary = $data['summary'];
        $this->assertGreaterThanOrEqual(4, $summary['total']);
        $this->assertSame($summary['total'] - $summary['established'], $summary['new']);
        $this->assertGreaterThanOrEqual(3, $summary['established']);
        $this->assertGreaterThanOrEqual(1, $summary['verified']);
        $this->assertGreaterThanOrEqual(1, $summary['active7d']);
        $this->assertGreaterThanOrEqual(2, $summary['active30d']);

        $byVersion = array_column($summary['byVersion'], 'count', 'version');
        $this->assertSame(1, $byVersion['9.9.9']);
        $this->assertSame(1, $byVersion['9.9.8']);
        $this->assertArrayNotHasKey('9.9.6', $byVersion, 'an instance that has not reported on 3 days is not counted');
        $this->assertArrayNotHasKey('9.9.7', $byVersion, 'only instances seen in the last 30 days are counted');
        $this->assertContains('licensed', array_column($summary['byEdition'], 'edition'));

        $this->assertLessThanOrEqual(500, count($data['instances']));
        $byId = array_column($data['instances'], null, 'instanceId');
        $this->assertSame(
            ['instanceId', 'edition', 'version', 'phpVersion', 'firstSeenAt', 'lastSeenAt', 'counts', 'verified', 'daysReported', 'established'],
            array_keys($byId[$recent]),
        );
        $this->assertSame(['organizations' => 1, 'users' => 2, 'companies' => 3, 'invoicesThisMonth' => 4], $byId[$recent]['counts']);
        $this->assertTrue($byId[$recent]['verified']);
        $this->assertFalse($byId[$old]['verified']);
        $this->assertSame(3, $byId[$recent]['daysReported']);
        $this->assertTrue($byId[$recent]['established']);
        $this->assertSame(2, $byId[$fresh]['daysReported']);
        $this->assertFalse($byId[$fresh]['established']);
        $this->assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $byId[$recent]['lastSeenAt']));
        $this->assertStringNotContainsString('token', json_encode($data));
        $this->assertStringNotContainsString('hash', json_encode($data));

        $order = array_column($data['instances'], 'lastSeenAt');
        $sorted = $order;
        rsort($sorted);
        $this->assertSame($sorted, $order, 'newest first');

        $events = array_column($data['events30d'], 'count', 'event');
        $this->assertLessThanOrEqual(50, count($data['events30d']));
        $this->assertArrayNotHasKey('zz.fresh.only', $events, 'events of instances that are not established are left out');
        if (isset($events['zz.test.only'])) {
            // The 60-day-old row stays out of the sum; other rows in the shared database can only add to it.
            $this->assertGreaterThanOrEqual(5, $events['zz.test.only']);
            $this->assertLessThan(105, $events['zz.test.only']);
        }
    }

    /** @param array<string, int> $events */
    private function addInstance(string $version, string $edition, string $seen, array $events, string $dayOffset = '-1 day', int $days = 3, bool $verified = false): string
    {
        $id = Uuid::v4()->toRfc4122();
        $this->instanceIds[] = $id;
        $stamp = (new \DateTimeImmutable($seen))->format('Y-m-d H:i:s');

        $this->db()->executeStatement(
            'INSERT INTO telemetry_instance (id, instance_id, first_seen_at, last_seen_at, version, edition, php_version, counts, token_hash, verified) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [Uuid::v7()->toRfc4122(), $id, $stamp, $stamp, $version, $edition, '8.2', json_encode(['organizations' => 1, 'users' => 2, 'companies' => 3, 'invoicesThisMonth' => 4]), hash('sha256', 'secret-' . $id), (int) $verified],
        );
        for ($i = 0; $i < $days; $i++) {
            $this->db()->executeStatement(
                'INSERT INTO telemetry_instance_day (id, instance_id, day, events, platforms) VALUES (?, ?, ?, ?, ?)',
                [Uuid::v7()->toRfc4122(), $id, (new \DateTimeImmutable($dayOffset . ' -' . $i . ' days', new \DateTimeZone('UTC')))->format('Y-m-d'), json_encode($i === 0 ? $events : []), json_encode(['web' => 1])],
            );
        }

        return $id;
    }

    private function db(): Connection
    {
        return static::getContainer()->get('doctrine')->getConnection();
    }
}
