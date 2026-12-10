<?php

namespace App\Service\Telemetry;

use Symfony\Component\Uid\Uuid;

/** Strict check of a report sent by a self-hosted install. Returns only what is stored. */
class InstanceReportValidator
{
    public function __construct(private readonly string $projectDir) {}

    private const MAX_COUNT = 1_000_000_000;
    private const COUNT_KEYS = ['organizations', 'users', 'companies', 'invoicesThisMonth'];

    /**
     * @return array{token: ?string, instanceId: string, version: string, edition: string, phpVersion: string, counts: array<string, int>, day: \DateTimeImmutable, events: array<string, int>, platforms: array<string, int>}
     *
     * @throws \InvalidArgumentException with the reason, safe to show to the sender
     */
    public function validate(string $body, ?\DateTimeImmutable $now = null): array
    {
        try {
            // Objects stay objects, so a JSON list is not mistaken for a map with keys 0, 1, 2.
            $data = json_decode($body, false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException('Body is not valid JSON.');
        }
        if (!$data instanceof \stdClass) {
            throw new \InvalidArgumentException('Body must be a JSON object.');
        }

        if (($data->schema ?? null) !== 1) {
            throw new \InvalidArgumentException('schema must be 1.');
        }

        $instanceId = $data->instanceId ?? null;
        if (!\is_string($instanceId) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $instanceId) !== 1 || !Uuid::isValid($instanceId)) {
            throw new \InvalidArgumentException('instanceId must be a UUID.');
        }

        $version = $data->version ?? null;
        if (!\is_string($version) || preg_match('/^\d+\.\d+\.\d+$/', $version) !== 1 || \strlen($version) > 20) {
            throw new \InvalidArgumentException('version must look like 1.2.3.');
        }

        // A report from a newer release than this server is not from a real install.
        $own = $this->ownVersion();
        if ($own !== null && version_compare($version, $own, '>')) {
            throw new \InvalidArgumentException('version is newer than this server.');
        }

        $edition = $data->edition ?? null;
        if (!\in_array($edition, [InstanceTelemetry::EDITION_COMMUNITY, InstanceTelemetry::EDITION_LICENSED], true)) {
            throw new \InvalidArgumentException('edition must be community or licensed.');
        }

        $phpVersion = $data->phpVersion ?? null;
        if (!\is_string($phpVersion) || preg_match('/^\d+\.\d+$/', $phpVersion) !== 1 || \strlen($phpVersion) > 20) {
            throw new \InvalidArgumentException('phpVersion must look like 8.2.');
        }

        $rawCounts = $data->counts ?? null;
        if (!$rawCounts instanceof \stdClass) {
            throw new \InvalidArgumentException('counts must be an object.');
        }
        $counts = [];
        foreach (self::COUNT_KEYS as $key) {
            $counts[$key] = $this->count($rawCounts->{$key} ?? null, 'counts.' . $key);
        }

        $token = $data->token ?? null;

        return [
            'token' => \is_string($token) ? $token : null,
            'instanceId' => strtolower($instanceId),
            'version' => $version,
            'edition' => $edition,
            'phpVersion' => $phpVersion,
            'counts' => $counts,
            'day' => $this->day($data->day ?? null, $now),
            'events' => $this->map($data->events ?? null, 'events'),
            'platforms' => $this->map($data->platforms ?? null, 'platforms'),
        ];
    }

    private function ownVersion(): ?string
    {
        $file = $this->projectDir . '/VERSION.txt';
        $version = is_file($file) ? trim((string) file_get_contents($file)) : '';

        return preg_match('/^\d+\.\d+\.\d+$/', $version) === 1 ? $version : null;
    }

    private function count(mixed $value, string $name): int
    {
        if (!\is_int($value) || $value < 0 || $value > self::MAX_COUNT) {
            throw new \InvalidArgumentException($name . ' must be an integer from 0 to 1000000000.');
        }

        return $value;
    }

    private function day(mixed $value, ?\DateTimeImmutable $now): \DateTimeImmutable
    {
        $utc = new \DateTimeZone('UTC');
        $day = \is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $utc) : false;
        if ($day === false || $day->format('Y-m-d') !== $value) {
            throw new \InvalidArgumentException('day must be a date like 2026-12-09.');
        }

        $today = ($now ?? new \DateTimeImmutable('now', $utc))->setTimezone($utc)->setTime(0, 0);
        if ($day > $today) {
            throw new \InvalidArgumentException('day is in the future.');
        }
        if ($day < $today->modify('-7 days')) {
            throw new \InvalidArgumentException('day is older than 7 days.');
        }

        return $day;
    }

    /** @return array<string, int> */
    private function map(mixed $value, string $name): array
    {
        if (!$value instanceof \stdClass) {
            throw new \InvalidArgumentException($name . ' must be an object.');
        }

        $entries = (array) $value;
        if (\count($entries) > 200) {
            throw new \InvalidArgumentException($name . ' has more than 200 keys.');
        }

        $out = [];
        foreach ($entries as $key => $count) {
            $key = (string) $key;
            if (preg_match('/^[a-z0-9_.]{1,100}$/', $key) !== 1) {
                throw new \InvalidArgumentException($name . ' has an invalid key.');
            }
            $out[$key] = $this->count($count, $name . '.' . $key);
        }

        return $out;
    }
}
