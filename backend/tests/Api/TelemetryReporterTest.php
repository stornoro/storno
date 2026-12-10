<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Repository\CompanyRepository;
use App\Repository\OrganizationRepository;
use App\Service\JwtLicenseDecoder;
use App\Service\LicenseValidationService;
use App\Service\Telemetry\InstanceTelemetry;
use App\Service\Telemetry\TelemetryReporter;
use App\Service\Telemetry\TelemetrySignature;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Uid\Uuid;

class TelemetryReporterTest extends KernelTestCase
{
    /** @var list<string> */
    private array $eventNames = [];

    protected function tearDown(): void
    {
        $this->db()->executeStatement("DELETE FROM app_setting WHERE setting_key = 'telemetry.instance_token'");
        if ($this->eventNames !== []) {
            $this->db()->executeStatement('DELETE FROM telemetry_event WHERE event IN (?)', [$this->eventNames], [ArrayParameterType::STRING]);
        }

        parent::tearDown();
    }

    public function testPayloadHasExactlyTheAgreedKeys(): void
    {
        $payload = $this->reporter()->buildPayload();

        $this->assertSame(['schema', 'instanceId', 'version', 'edition', 'phpVersion', 'counts', 'day', 'events', 'platforms'], array_keys($payload));
        $this->assertSame(['organizations', 'users', 'companies', 'invoicesThisMonth'], array_keys($payload['counts']));
        $this->assertSame(1, $payload['schema']);
        $this->assertTrue(Uuid::isValid($payload['instanceId']));
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $payload['version']);
        $this->assertSame('community', $payload['edition']);
        $this->assertMatchesRegularExpression('/^\d+\.\d+$/', $payload['phpVersion']);
        $this->assertSame((new \DateTimeImmutable('yesterday', new \DateTimeZone('UTC')))->format('Y-m-d'), $payload['day']);
        foreach ($payload['counts'] as $count) {
            $this->assertIsInt($count);
        }
    }

    public function testInstanceIdIsStableAcrossReports(): void
    {
        $this->assertSame($this->reporter()->buildPayload()['instanceId'], $this->reporter()->buildPayload()['instanceId']);
        $this->assertSame(1, (int) $this->db()->fetchOne("SELECT COUNT(*) FROM app_setting WHERE setting_key = 'telemetry.instance_id'"));
    }

    public function testEventsAndPlatformsCoverOnlyTheLastFullUtcDay(): void
    {
        $name = 'test.report.' . bin2hex(random_bytes(4));
        $this->eventNames[] = $name;
        $utc = new \DateTimeZone('UTC');
        $local = new \DateTimeZone(date_default_timezone_get());
        $yesterday = new \DateTimeImmutable('yesterday 12:00', $utc);

        $this->insertEvent($name, 'web', $yesterday->setTimezone($local));
        $this->insertEvent($name, 'web', $yesterday->setTimezone($local));
        $this->insertEvent($name, 'mobile', $yesterday->setTimezone($local));
        $this->insertEvent($name, 'web', $yesterday->modify('-1 day')->setTimezone($local));
        $this->insertEvent($name, 'web', (new \DateTimeImmutable('today 01:00', $utc))->setTimezone($local));

        $payload = $this->reporter()->buildPayload();

        $this->assertSame(3, $payload['events'][$name]);
        $this->assertGreaterThanOrEqual(2, $payload['platforms']['web']);
        $this->assertGreaterThanOrEqual(1, $payload['platforms']['mobile']);
    }

    public function testPayloadCarriesNoIdentifyingData(): void
    {
        $json = json_encode($this->reporter()->buildPayload(), JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString('@', $json);
        $this->assertStringNotContainsString('http', $json);
    }

    public function testCommandDoesNothingOnTheCollector(): void
    {
        // The test environment has a Stripe key and no license key, so it is the collector.
        $tester = new CommandTester((new Application(static::bootKernel()))->find('app:telemetry:report'));
        $tester->execute(['--dry-run' => true]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('collects reports. Nothing sent.', $tester->getDisplay());
    }

    public function testNetworkFailureIsReportedAsFalseAndNeverThrown(): void
    {
        $failing = new MockHttpClient(static fn () => throw new \Symfony\Component\HttpClient\Exception\TransportException('down'));
        $this->assertFalse($this->reporterWith($failing)->send(['schema' => 1]));
    }

    public function testSendPostsJsonToTheInstancesPathWithoutRedirects(): void
    {
        $seen = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$seen) {
            $seen = [$method, $url, $options['max_redirects'], $options['timeout']];

            return new MockResponse('{"status":"accepted"}', ['http_code' => 202]);
        });

        $this->assertTrue($this->reporterWith($client)->send(['schema' => 1]));
        $this->assertSame('POST', $seen[0]);
        $this->assertStringEndsWith('/api/v1/telemetry/instances', $seen[1]);
        $this->assertSame(0, $seen[2]);
        $this->assertEquals(10, $seen[3]);
    }

    public function testTokenFromTheResponseIsSavedAndSentOnTheNextReport(): void
    {
        $sent = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$sent) {
            $sent[] = json_decode($options['body'], true);

            return new MockResponse(count($sent) === 1 ? '{"status":"accepted","token":"' . str_repeat('ab', 32) . '"}' : '{"status":"accepted"}', ['http_code' => 202]);
        });
        $reporter = $this->reporterWith($client);

        $this->assertTrue($reporter->send(['schema' => 1]));
        $this->assertTrue($reporter->send(['schema' => 1]));

        $this->assertArrayNotHasKey('token', $sent[0]);
        $this->assertSame(str_repeat('ab', 32), $sent[1]['token']);
        $this->assertSame(str_repeat('ab', 32), static::getContainer()->get(InstanceTelemetry::class)->getToken());
    }

    public function testRefusalIsLoggedWithTheFixAndNeverThrown(): void
    {
        $logger = new class extends NullLogger {
            public array $warnings = [];

            public function warning(\Stringable|string $message, array $context = []): void
            {
                $this->warnings[] = (string) $message;
            }
        };
        $client = new MockHttpClient(new MockResponse('{"error":"Instance token mismatch."}', ['http_code' => 403]));

        $this->assertFalse($this->reporterWith($client, $logger)->send(['schema' => 1]));
        $this->assertCount(1, $logger->warnings);
        $this->assertStringContainsString('app_setting', $logger->warnings[0]);
        $this->assertStringContainsString('telemetry.instance_token', $logger->warnings[0]);
    }

    public function testDryRunHidesTheToken(): void
    {
        $reporter = $this->reporter();
        static::getContainer()->get(InstanceTelemetry::class)->saveToken(str_repeat('cd', 32));

        $shown = $reporter->withToken(['schema' => 1], '<hidden>');
        $this->assertSame('<hidden>', $shown['token']);
        $this->assertStringNotContainsString(str_repeat('cd', 32), json_encode($shown));
    }

    public function testLicensedInstanceSignsTheExactBodyAndNeverSendsTheKey(): void
    {
        $key = bin2hex(random_bytes(16));
        $seen = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$seen) {
            $seen = ['body' => $options['body'], 'headers' => $options['headers']];

            return new MockResponse('{"status":"accepted"}', ['http_code' => 202]);
        });

        $this->assertTrue($this->reporterWith($client, null, $key)->send(['schema' => 1]));

        $headers = [];
        foreach ($seen['headers'] as $line) {
            [$name, $value] = explode(': ', $line, 2);
            $headers[strtolower($name)] = $value;
        }
        $this->assertSame(TelemetrySignature::fingerprint($key), $headers['x-storno-license-fingerprint']);
        $this->assertSame(TelemetrySignature::sign($key, $seen['body']), $headers['x-storno-signature']);
        $this->assertStringNotContainsString($key, $seen['body'] . json_encode($headers));
    }

    public function testNoSignatureWithoutALegacyLicenseKey(): void
    {
        $this->assertSame([], $this->validationService('')->signTelemetryBody('{}'));
        // A JWT license is checked offline and sends nothing to verify.
        $this->assertSame([], $this->validationService('eyJhbGciOi.payload.sig')->signTelemetryBody('{}'));
    }

    private function validationService(string $key): LicenseValidationService
    {
        $c = static::getContainer();

        return new LicenseValidationService(
            new MockHttpClient(),
            $c->get(OrganizationRepository::class),
            $c->get(CompanyRepository::class),
            $c->get('doctrine')->getManager(),
            new ArrayAdapter(),
            new NullLogger(),
            $c->get(JwtLicenseDecoder::class),
            $key,
            'http://localhost',
            'http://localhost',
        );
    }

    private function reporterWith(MockHttpClient $client, ?NullLogger $logger = null, string $licenseKey = ''): TelemetryReporter
    {
        $c = static::getContainer();

        return new TelemetryReporter(
            $this->db(),
            $this->validationService($licenseKey),
            $c->get(InstanceTelemetry::class),
            $client,
            $logger ?? new NullLogger(),
            dirname(__DIR__, 2),
        );
    }

    private function insertEvent(string $event, string $platform, \DateTimeImmutable $at): void
    {
        $this->db()->executeStatement(
            'INSERT INTO telemetry_event (id, user_id, company_id, event, properties, platform, app_version, created_at) VALUES (?, ?, NULL, ?, ?, ?, NULL, ?)',
            [Uuid::v7()->toRfc4122(), Uuid::v7()->toRfc4122(), $event, '[]', $platform, $at->format('Y-m-d H:i:s')],
        );
    }

    private function reporter(): TelemetryReporter
    {
        return static::getContainer()->get(TelemetryReporter::class);
    }

    private function db(): Connection
    {
        return static::getContainer()->get('doctrine')->getConnection();
    }
}
