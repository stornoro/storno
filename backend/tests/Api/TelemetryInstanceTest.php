<?php

declare(strict_types=1);

namespace App\Tests\Api;

use Doctrine\DBAL\ArrayParameterType;
use App\Service\Telemetry\NewInstanceGate;
use App\Service\Telemetry\TelemetrySignature;
use Doctrine\DBAL\Connection;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Uuid;

/**
 * The collector (POST /api/v1/telemetry/instances) and the TELEMETRY_ENABLED switch on both
 * telemetry endpoints. Rows are keyed by random instance ids and removed again, the suite shares one database.
 */
class TelemetryInstanceTest extends ApiTestCase
{
    private const URI = '/api/v1/telemetry/instances';

    /** @var list<string> */
    private array $instanceIds = [];
    /** @var list<string> */
    private array $eventNames = [];
    /** @var array<string, string> instance id => token handed out by the collector */
    private array $tokens = [];
    /** @var list<string> */
    private array $licenseKeys = [];
    private ?string $envBefore = null;
    private bool $envTouched = false;

    protected function tearDown(): void
    {
        $db = $this->db();
        if ($this->instanceIds !== []) {
            foreach (['telemetry_instance', 'telemetry_instance_day'] as $table) {
                $db->executeStatement("DELETE FROM {$table} WHERE instance_id IN (?)", [$this->instanceIds], [ArrayParameterType::STRING]);
            }
        }
        if ($this->licenseKeys !== []) {
            $db->executeStatement('DELETE FROM license_key WHERE license_key IN (?)', [$this->licenseKeys], [ArrayParameterType::STRING]);
        }
        if ($this->eventNames !== []) {
            $db->executeStatement('DELETE FROM telemetry_event WHERE event IN (?)', [$this->eventNames], [ArrayParameterType::STRING]);
        }
        if ($this->envTouched) {
            $this->setEnabled($this->envBefore);
        }

        parent::tearDown();
    }

    public function testReportIsAcceptedAndStored(): void
    {
        $body = $this->validBody();
        $this->post($body);

        $this->assertResponseStatusCodeSame(202);
        $answer = $this->decodeResponse();
        $this->assertSame(['status', 'token'], array_keys($answer));
        $this->assertSame('accepted', $answer['status']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $answer['token']);

        $instance = $this->db()->fetchAssociative('SELECT * FROM telemetry_instance WHERE instance_id = ?', [$body['instanceId']]);
        $this->assertSame(hash('sha256', $answer['token']), $instance['token_hash'], 'only the hash is stored');
        $this->assertSame(0, (int) $instance['verified']);
        $this->assertNotFalse($instance);
        $this->assertSame('2.7.67', $instance['version']);
        $this->assertSame('community', $instance['edition']);
        $this->assertSame('8.2', $instance['php_version']);
        $this->assertEquals(['organizations' => 1, 'users' => 3, 'companies' => 2, 'invoicesThisMonth' => 40], json_decode($instance['counts'], true));
        $this->assertSame($instance['first_seen_at'], $instance['last_seen_at']);

        $day = $this->db()->fetchAssociative('SELECT * FROM telemetry_instance_day WHERE instance_id = ?', [$body['instanceId']]);
        $this->assertSame($body['day'], $day['day']);
        $this->assertEquals(['invoice.created' => 5, 'client.created' => 2], json_decode($day['events'], true));
        $this->assertEquals(['web' => 6, 'mobile' => 1], json_decode($day['platforms'], true));
    }

    public function testNothingElseIsStored(): void
    {
        $body = $this->validBody() + ['hostname' => 'example.test', 'licenseKey' => 'zz-license-zz', 'extra' => ['a' => 1]];
        $this->post($body);
        $this->assertResponseStatusCodeSame(202);

        $dump = json_encode($this->db()->fetchAllAssociative('SELECT * FROM telemetry_instance WHERE instance_id = ?', [$body['instanceId']]));
        $dump .= json_encode($this->db()->fetchAllAssociative('SELECT * FROM telemetry_instance_day WHERE instance_id = ?', [$body['instanceId']]));
        // The license value holds letters outside 0-9a-f, so a random UUID in the dump can never contain it.
        foreach (['example.test', 'zz-license-zz', 'hostname', 'licenseKey', 'extra', '127.0.0.1'] as $needle) {
            $this->assertStringNotContainsString($needle, $dump);
        }
    }

    public function testSecondReportUpdatesTheInstanceAndReplacesTheDay(): void
    {
        $body = $this->validBody();
        $this->post($body);

        $second = $body;
        $second['version'] = '2.7.66';
        $second['counts']['users'] = 9;
        $second['events'] = ['invoice.created' => 11];
        $second['platforms'] = ['mobile' => 11];
        $this->post($second);
        $this->assertResponseStatusCodeSame(202);

        $this->assertSame(1, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM telemetry_instance WHERE instance_id = ?', [$body['instanceId']]));
        $this->assertSame(1, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM telemetry_instance_day WHERE instance_id = ?', [$body['instanceId']]));

        $instance = $this->db()->fetchAssociative('SELECT * FROM telemetry_instance WHERE instance_id = ?', [$body['instanceId']]);
        $this->assertSame('2.7.66', $instance['version']);
        $this->assertSame(9, json_decode($instance['counts'], true)['users']);
        $day = $this->db()->fetchAssociative('SELECT * FROM telemetry_instance_day WHERE instance_id = ?', [$body['instanceId']]);
        $this->assertSame(['invoice.created' => 11], json_decode($day['events'], true));
        $this->assertSame(['mobile' => 11], json_decode($day['platforms'], true));
    }

    public function testEmptyEventsAndPlatformsAreAccepted(): void
    {
        $body = $this->validBody();
        $body['events'] = new \stdClass();
        $body['platforms'] = new \stdClass();
        $this->post($body);
        $this->assertResponseStatusCodeSame(202);

        $day = $this->db()->fetchAssociative('SELECT events, platforms FROM telemetry_instance_day WHERE instance_id = ?', [$body['instanceId']]);
        $this->assertSame('{}', $day['events']);
    }

    #[DataProvider('invalidBodies')]
    public function testInvalidReportIs400AndStoresNothing(string $name, callable $mutate): void
    {
        $body = $this->validBody();
        $body = $mutate($body);
        $this->client->request('POST', self::URI, [], [], $this->buildHeaders(), is_string($body) ? $body : json_encode($body));

        $this->assertResponseStatusCodeSame(400, $name);
        $this->assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM telemetry_instance WHERE instance_id = ?', [$this->instanceIds[0] ?? 'none']));
    }

    public static function invalidBodies(): iterable
    {
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $many = [];
        for ($i = 0; $i < 201; $i++) {
            $many['e' . $i] = 1;
        }

        yield 'not json' => ['not json', fn () => '{nope'];
        yield 'json list' => ['json list', fn () => '[1,2]'];
        yield 'version newer than the server' => ['version newer than the server', fn (array $b) => ['version' => '999.0.0'] + $b];
        yield 'schema 2' => ['schema 2', fn (array $b) => ['schema' => 2] + $b];
        yield 'schema string' => ['schema string', fn (array $b) => ['schema' => '1'] + $b];
        yield 'schema missing' => ['schema missing', function (array $b) { unset($b['schema']); return $b; }];
        yield 'instanceId not uuid' => ['instanceId not uuid', fn (array $b) => ['instanceId' => 'abc'] + $b];
        yield 'instanceId int' => ['instanceId int', fn (array $b) => ['instanceId' => 5] + $b];
        yield 'version two parts' => ['version two parts', fn (array $b) => ['version' => '2.7'] + $b];
        yield 'version suffix' => ['version suffix', fn (array $b) => ['version' => '2.7.1-rc'] + $b];
        yield 'edition other' => ['edition other', fn (array $b) => ['edition' => 'saas'] + $b];
        yield 'phpVersion patch' => ['phpVersion patch', fn (array $b) => ['phpVersion' => '8.2.1'] + $b];
        yield 'count negative' => ['count negative', function (array $b) { $b['counts']['users'] = -1; return $b; }];
        yield 'count too big' => ['count too big', function (array $b) { $b['counts']['users'] = 1_000_000_001; return $b; }];
        yield 'count float' => ['count float', function (array $b) { $b['counts']['users'] = 1.5; return $b; }];
        yield 'count string' => ['count string', function (array $b) { $b['counts']['users'] = '3'; return $b; }];
        yield 'count missing' => ['count missing', function (array $b) { unset($b['counts']['companies']); return $b; }];
        yield 'counts not object' => ['counts not object', fn (array $b) => ['counts' => 5] + $b];
        yield 'day not a date' => ['day not a date', fn (array $b) => ['day' => '2026-02-30'] + $b];
        yield 'day wrong format' => ['day wrong format', fn (array $b) => ['day' => '20261209'] + $b];
        yield 'day in the future' => ['day in the future', fn (array $b) => ['day' => $today->modify('+1 day')->format('Y-m-d')] + $b];
        yield 'day older than 7 days' => ['day older than 7 days', fn (array $b) => ['day' => $today->modify('-8 days')->format('Y-m-d')] + $b];
        yield 'events list' => ['events list', fn (array $b) => ['events' => [1, 2]] + $b];
        yield 'events string' => ['events string', fn (array $b) => ['events' => 'x'] + $b];
        yield 'events bad key' => ['events bad key', fn (array $b) => ['events' => ['Invoice Created' => 1]] + $b];
        yield 'events key too long' => ['events key too long', fn (array $b) => ['events' => [str_repeat('a', 101) => 1]] + $b];
        yield 'events negative' => ['events negative', fn (array $b) => ['events' => ['a' => -1]] + $b];
        yield 'events too big' => ['events too big', fn (array $b) => ['events' => ['a' => 1_000_000_001]] + $b];
        yield 'events nested' => ['events nested', fn (array $b) => ['events' => ['a' => [1]]] + $b];
        yield 'events 201 keys' => ['events 201 keys', fn (array $b) => ['events' => $many] + $b];
        yield 'platforms bad key' => ['platforms bad key', fn (array $b) => ['platforms' => ['Web!' => 1]] + $b];
        yield 'platforms missing' => ['platforms missing', function (array $b) { unset($b['platforms']); return $b; }];
    }

    public function testDayBoundsAreInclusive(): void
    {
        $today = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        foreach ([$today->format('Y-m-d'), $today->modify('-7 days')->format('Y-m-d')] as $day) {
            $body = ['day' => $day] + $this->validBody();
            $this->post($body);
            $this->assertResponseStatusCodeSame(202, $day);
        }
    }

    public function testOversizeBodyIs413(): void
    {
        $body = $this->validBody();
        $body['padding'] = str_repeat('x', 17000);
        $this->post($body);

        $this->assertResponseStatusCodeSame(413);
        $this->assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM telemetry_instance WHERE instance_id = ?', [$body['instanceId']]));
    }

    public function testNoCredentialsAreNeeded(): void
    {
        $this->token = null;
        $this->post($this->validBody());
        $this->assertResponseStatusCodeSame(202);
    }

    public function testDisabledCollectorAnswers202AndStoresNothing(): void
    {
        $this->disable();
        $body = $this->validBody();
        $this->post($body);

        $this->assertResponseStatusCodeSame(202);
        $this->assertSame(['status' => 'accepted'], $this->decodeResponse());
        $this->assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM telemetry_instance WHERE instance_id = ?', [$body['instanceId']]));
        $this->assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM telemetry_instance_day WHERE instance_id = ?', [$body['instanceId']]));
    }

    public function testDisabledSwitchOnUsageEventsAnswers202AndStoresNothing(): void
    {
        $this->disable();
        $event = 'test.switch.' . bin2hex(random_bytes(4));
        $this->eventNames[] = $event;

        $this->login();
        $data = $this->apiPost('/api/v1/telemetry', ['events' => [['event' => $event, 'properties' => []]], 'platform' => 'web']);

        $this->assertResponseStatusCodeSame(202);
        $this->assertSame(['status' => 'accepted'], $data);
        $this->assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM telemetry_event WHERE event = ?', [$event]));
    }

    public function testEnabledSwitchOnUsageEventsStillStores(): void
    {
        $event = 'test.switch.' . bin2hex(random_bytes(4));
        $this->eventNames[] = $event;

        $this->login();
        $this->apiPost('/api/v1/telemetry', ['events' => [['event' => $event, 'properties' => []]], 'platform' => 'web']);

        $this->assertResponseStatusCodeSame(202);
        $this->assertSame(1, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM telemetry_event WHERE event = ?', [$event]));
    }

    public function testTokenIsIssuedOnceAndRequiredAfterwards(): void
    {
        $body = $this->validBody();
        $this->post($body);
        $token = $this->tokens[$body['instanceId']];
        $this->assertNotSame('', $token);

        // The second report carries the token and is accepted without a new one.
        $this->post($body);
        $this->assertResponseStatusCodeSame(202);
        $this->assertSame(['status' => 'accepted'], $this->decodeResponse());

        // Without it, or with another one, the answer is 403 and the row stays as it was.
        $before = $this->db()->fetchAssociative('SELECT * FROM telemetry_instance WHERE instance_id = ?', [$body['instanceId']]);
        $dayBefore = $this->db()->fetchAssociative('SELECT * FROM telemetry_instance_day WHERE instance_id = ?', [$body['instanceId']]);
        foreach ([null, str_repeat('0', 64), 12345] as $wrong) {
            $changed = $body;
            $changed['version'] = '2.7.1';
            $changed['events'] = ['hijack' => 1];
            if ($wrong !== null) {
                $changed['token'] = $wrong;
            }
            $this->client->request('POST', self::URI, [], [], $this->buildHeaders(), json_encode($changed));
            $this->assertResponseStatusCodeSame(403);
            $this->assertSame(['error' => 'Instance token mismatch.'], $this->decodeResponse());
        }
        $this->assertSame($before, $this->db()->fetchAssociative('SELECT * FROM telemetry_instance WHERE instance_id = ?', [$body['instanceId']]));
        $this->assertSame($dayBefore, $this->db()->fetchAssociative('SELECT * FROM telemetry_instance_day WHERE instance_id = ?', [$body['instanceId']]));
    }

    public function testNewInstanceOverTheGlobalLimitGetsNoTokenAndNothingIsStored(): void
    {
        $known = $this->validBody();
        $this->post($known);

        $gate = new NewInstanceGate($this->db(), $this->limiter(), 0);
        $new = $this->validBody();
        $this->withReplacedServices([NewInstanceGate::class => $gate], function () use ($new, $known): void {
            $this->post($new);
            $this->assertResponseStatusCodeSame(202);
            $this->assertSame(['status' => 'accepted'], $this->decodeResponse());

            // A known instance is never affected by the limit.
            $this->post($known);
            $this->assertResponseStatusCodeSame(202);
        });

        $this->assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM telemetry_instance WHERE instance_id = ?', [$new['instanceId']]));
        $this->assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM telemetry_instance_day WHERE instance_id = ?', [$new['instanceId']]));
    }

    public function testGateLimitsNewInstancesPerAddressAndPerDay(): void
    {
        $gate = new NewInstanceGate($this->db(), $this->limiter());
        $this->assertSame(3, NewInstanceGate::MAX_NEW_PER_IP_PER_DAY);
        $this->assertSame(500, NewInstanceGate::MAX_NEW_PER_DAY);

        for ($i = 0; $i < NewInstanceGate::MAX_NEW_PER_IP_PER_DAY; $i++) {
            $this->assertTrue($gate->allow('198.51.100.7'), 'registration ' . $i);
        }
        $this->assertFalse($gate->allow('198.51.100.7'), 'the fourth from one address');
        $this->assertTrue($gate->allow('198.51.100.8'), 'another address is not affected');

        // The global cap counts instances first seen in the last 24 hours; set it to what is there now.
        $recent = (int) $this->db()->fetchOne('SELECT COUNT(*) FROM telemetry_instance WHERE first_seen_at >= ?', [(new \DateTimeImmutable('-24 hours'))->format('Y-m-d H:i:s')]);
        $this->assertFalse((new NewInstanceGate($this->db(), $this->limiter(), $recent))->allow('198.51.100.9'));
        $this->assertTrue((new NewInstanceGate($this->db(), $this->limiter(), $recent + 1))->allow('198.51.100.9'));
    }

    public function testValidSignatureMarksTheInstanceVerified(): void
    {
        $key = $this->addLicenseKey(true);
        $body = $this->validBody();
        $raw = json_encode($body);
        $this->client->request('POST', self::URI, [], [], $this->buildHeaders([
            TelemetrySignature::HEADER_FINGERPRINT => TelemetrySignature::fingerprint($key),
            TelemetrySignature::HEADER_SIGNATURE => TelemetrySignature::sign($key, $raw),
        ]), $raw);

        $this->assertResponseStatusCodeSame(202);
        $row = $this->db()->fetchAssociative('SELECT * FROM telemetry_instance WHERE instance_id = ?', [$body['instanceId']]);
        $this->assertSame(1, (int) $row['verified']);
        $this->assertStringNotContainsString($key, json_encode($row), 'the license is not recorded');
    }

    public function testInvalidOrMissingSignatureNeverFailsTheRequest(): void
    {
        $key = $this->addLicenseKey(true);
        $revoked = $this->addLicenseKey(false);
        $cases = [
            'wrong signature' => [TelemetrySignature::fingerprint($key), str_repeat('a', 64), null],
            'unknown fingerprint' => [str_repeat('b', 64), str_repeat('a', 64), null],
            'signature of another body' => [TelemetrySignature::fingerprint($key), TelemetrySignature::sign($key, 'other'), null],
            'revoked key' => [TelemetrySignature::fingerprint($revoked), null, $revoked],
            'no headers' => [null, null, null],
        ];

        foreach ($cases as $name => [$fingerprint, $signature, $signWith]) {
            $body = $this->validBody();
            $raw = json_encode($body);
            $headers = [];
            if ($fingerprint !== null) {
                $headers[TelemetrySignature::HEADER_FINGERPRINT] = $fingerprint;
                $headers[TelemetrySignature::HEADER_SIGNATURE] = $signWith !== null ? TelemetrySignature::sign($signWith, $raw) : $signature;
            }
            $this->client->request('POST', self::URI, [], [], $this->buildHeaders($headers), $raw);

            $this->assertResponseStatusCodeSame(202, $name);
            $this->assertSame(0, (int) $this->db()->fetchOne('SELECT verified FROM telemetry_instance WHERE instance_id = ?', [$body['instanceId']]), $name);
        }
    }

    public function testMissingSignatureDoesNotUnverifyAnInstance(): void
    {
        $key = $this->addLicenseKey(true);
        $body = $this->validBody();
        $raw = json_encode($body);
        $this->client->request('POST', self::URI, [], [], $this->buildHeaders([
            TelemetrySignature::HEADER_FINGERPRINT => TelemetrySignature::fingerprint($key),
            TelemetrySignature::HEADER_SIGNATURE => TelemetrySignature::sign($key, $raw),
        ]), $raw);
        $this->tokens[$body['instanceId']] = json_decode($this->client->getResponse()->getContent(), true)['token'];

        $this->post($body);

        $this->assertResponseStatusCodeSame(202);
        $this->assertSame(1, (int) $this->db()->fetchOne('SELECT verified FROM telemetry_instance WHERE instance_id = ?', [$body['instanceId']]));
    }

    private function addLicenseKey(bool $active): string
    {
        $key = bin2hex(random_bytes(16));
        $this->licenseKeys[] = $key;
        $this->db()->executeStatement(
            'INSERT INTO license_key (id, organization_id, license_key, active, created_at) VALUES (?, (SELECT id FROM organization LIMIT 1), ?, ?, ?)',
            [Uuid::v7()->toRfc4122(), $key, (int) $active, (new \DateTimeImmutable())->format('Y-m-d H:i:s')],
        );

        return $key;
    }

    private function limiter(): RateLimiterFactory
    {
        return new RateLimiterFactory(
            ['id' => 'test_new_instance', 'policy' => 'sliding_window', 'limit' => NewInstanceGate::MAX_NEW_PER_IP_PER_DAY, 'interval' => '24 hours'],
            new InMemoryStorage(),
        );
    }

    /** @return array<string, mixed> */
    private function validBody(): array
    {
        $id = Uuid::v4()->toRfc4122();
        $this->instanceIds[] = $id;

        return [
            'schema' => 1,
            'instanceId' => $id,
            'version' => '2.7.67',
            'edition' => 'community',
            'phpVersion' => '8.2',
            'counts' => ['organizations' => 1, 'users' => 3, 'companies' => 2, 'invoicesThisMonth' => 40],
            'day' => (new \DateTimeImmutable('yesterday', new \DateTimeZone('UTC')))->format('Y-m-d'),
            'events' => ['invoice.created' => 5, 'client.created' => 2],
            'platforms' => ['web' => 6, 'mobile' => 1],
        ];
    }

    /** @param array<string, mixed> $body */
    private function post(array $body, array $headers = []): void
    {
        // Once the collector has issued a token for the instance, later reports carry it, as the reporter does.
        if (!isset($body['token']) && isset($this->tokens[$body['instanceId'] ?? ''])) {
            $body['token'] = $this->tokens[$body['instanceId']];
        }
        $this->client->request('POST', self::URI, [], [], $this->buildHeaders($headers), json_encode($body));

        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
        if (is_array($answer) && isset($answer['token'], $body['instanceId'])) {
            $this->tokens[$body['instanceId']] = $answer['token'];
        }
    }

    private function disable(): void
    {
        $this->envBefore = $_SERVER['TELEMETRY_ENABLED'] ?? null;
        $this->envTouched = true;
        $this->setEnabled('false');
    }

    private function setEnabled(?string $value): void
    {
        if ($value === null) {
            unset($_SERVER['TELEMETRY_ENABLED'], $_ENV['TELEMETRY_ENABLED']);
            putenv('TELEMETRY_ENABLED');

            return;
        }
        $_SERVER['TELEMETRY_ENABLED'] = $_ENV['TELEMETRY_ENABLED'] = $value;
        putenv('TELEMETRY_ENABLED=' . $value);
    }

    private function db(): Connection
    {
        return static::getContainer()->get('doctrine')->getConnection();
    }
}
