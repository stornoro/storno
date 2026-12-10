<?php

namespace App\Service\Telemetry;

use Doctrine\DBAL\Connection;

/**
 * Decides what to do with a validated report: trust on first use for the instance token,
 * caps on new instances, and the optional license signature.
 */
class InstanceReportCollector
{
    public function __construct(
        private readonly Connection $connection,
        private readonly InstanceReportStore $store,
        private readonly NewInstanceGate $gate,
    ) {}

    /**
     * @param array<string, mixed> $report validated report, with the token it carried under 'token'
     *
     * @return string|null a new token to hand to the instance, null when there is none to hand out
     *
     * @throws InstanceTokenMismatchException a known instance without its token
     */
    public function collect(array $report, ?string $clientIp, ?string $fingerprint, ?string $signature, string $rawBody): ?string
    {
        $verified = $this->isSignatureValid($fingerprint, $signature, $rawBody);
        $knownHash = $this->store->findTokenHash($report['instanceId']);

        if ($knownHash !== null) {
            $token = $report['token'] ?? null;
            if (!\is_string($token) || !hash_equals($knownHash, hash('sha256', $token))) {
                throw new InstanceTokenMismatchException();
            }
            $this->store->update($report, $verified);

            return null;
        }

        // Over a limit the report is dropped quietly; the instance tries again tomorrow.
        if (!$this->gate->allow($clientIp)) {
            return null;
        }

        $token = bin2hex(random_bytes(32));
        if (!$this->store->create($report, hash('sha256', $token), $verified)) {
            // Registered between the lookup and the insert, and this sender holds no token for it.
            throw new InstanceTokenMismatchException();
        }

        return $token;
    }

    private function isSignatureValid(?string $fingerprint, ?string $signature, string $rawBody): bool
    {
        if ($fingerprint === null || $signature === null || $fingerprint === '' || $signature === '') {
            return false;
        }

        foreach ($this->connection->fetchFirstColumn('SELECT license_key FROM license_key WHERE active = 1') as $key) {
            if (hash_equals(TelemetrySignature::fingerprint((string) $key), strtolower($fingerprint))) {
                return hash_equals(TelemetrySignature::sign((string) $key, $rawBody), strtolower($signature));
            }
        }

        return false;
    }
}
