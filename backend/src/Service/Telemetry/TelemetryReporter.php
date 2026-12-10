<?php

namespace App\Service\Telemetry;

use App\Service\LicenseValidationService;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Builds the daily usage report of a self-hosted install and sends it to the SaaS. */
class TelemetryReporter
{
    public function __construct(
        private readonly Connection $connection,
        private readonly LicenseValidationService $licenseValidation,
        private readonly InstanceTelemetry $instance,
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        private readonly string $projectDir,
    ) {}

    /**
     * Counts and totals only. Nothing here may identify a person, a company, a host or a license.
     *
     * @return array<string, mixed>
     */
    public function buildPayload(?\DateTimeImmutable $now = null): array
    {
        $utc = new \DateTimeZone('UTC');
        $day = ($now ?? new \DateTimeImmutable('now', $utc))->setTimezone($utc)->modify('yesterday')->setTime(0, 0);

        // telemetry_event.created_at is written in the PHP default time zone, so the UTC day is converted to it.
        $local = new \DateTimeZone(date_default_timezone_get());
        $from = $day->setTimezone($local)->format('Y-m-d H:i:s');
        $to = $day->modify('+1 day')->setTimezone($local)->format('Y-m-d H:i:s');

        $metrics = $this->licenseValidation->getInstanceMetrics();

        return [
            'schema' => 1,
            'instanceId' => $this->instance->getInstanceId(),
            'version' => $this->readVersion(),
            'edition' => $this->instance->getEdition(),
            'phpVersion' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
            'counts' => [
                'organizations' => (int) $metrics['orgCount'],
                'users' => (int) $metrics['userCount'],
                'companies' => (int) $metrics['companyCount'],
                'invoicesThisMonth' => (int) $metrics['invoicesThisMonth'],
            ],
            'day' => $day->format('Y-m-d'),
            'events' => $this->grouped('event', $from, $to),
            'platforms' => $this->grouped('platform', $from, $to),
        ];
    }

    /**
     * The payload as it is sent: with the instance token once the SaaS has issued one.
     *
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    public function withToken(array $payload, ?string $shown = null): array
    {
        $token = $this->instance->getToken();
        if ($token !== null) {
            $payload['token'] = $shown ?? $token;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return bool false when the request failed; the reason is logged
     */
    public function send(array $payload): bool
    {
        try {
            // The body is encoded here so the signature covers exactly the bytes that go out.
            $body = json_encode($this->withToken($payload), JSON_THROW_ON_ERROR);
            $response = $this->httpClient->request('POST', $this->instance->getUrl() . '/api/v1/telemetry/instances', [
                'body' => $body,
                'headers' => ['Content-Type' => 'application/json'] + $this->licenseValidation->signTelemetryBody($body),
                'timeout' => 10,
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();

            if ($status === 403) {
                $this->logger->warning('Telemetry report refused: the SaaS knows this instance id under another token. To register as a new instance, delete the rows telemetry.instance_id and telemetry.instance_token from the app_setting table.');

                return false;
            }
            if ($status !== 202) {
                $this->logger->warning('Telemetry report was not accepted', ['status' => $status]);

                return false;
            }

            $token = ((array) json_decode($response->getContent(false), true))['token'] ?? null;
            if (\is_string($token) && $token !== '') {
                $this->instance->saveToken($token);
            }

            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('Telemetry report failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /** @return array<string, int>|\stdClass */
    private function grouped(string $column, string $from, string $to): array|\stdClass
    {
        // $column is one of two literals from this class, never input.
        $rows = $this->connection->fetchAllKeyValue(
            "SELECT {$column}, COUNT(*) FROM telemetry_event WHERE created_at >= :from AND created_at < :to GROUP BY {$column}",
            ['from' => $from, 'to' => $to],
        );

        // Keys the collector would reject are dropped, so one odd event name cannot sink the whole report.
        $out = [];
        foreach ($rows as $key => $count) {
            if (preg_match('/^[a-z0-9_.]{1,100}$/', (string) $key) === 1) {
                $out[(string) $key] = (int) $count;
            }
        }
        arsort($out);
        $out = array_slice($out, 0, 200, true);

        // An empty map has to encode as {} for the collector.
        return $out === [] ? new \stdClass() : $out;
    }

    private function readVersion(): string
    {
        $file = $this->projectDir . '/VERSION.txt';
        $version = is_file($file) ? trim((string) file_get_contents($file)) : '';

        return preg_match('/^\d+\.\d+\.\d+$/', $version) === 1 ? $version : '0.0.0';
    }
}
