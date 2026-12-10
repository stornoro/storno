<?php

namespace App\Service\Telemetry;

/**
 * How a licensed self-hosted install proves a report comes from the holder of a license key
 * without sending the key. The fingerprint lets the SaaS find the key; the signature is an
 * HMAC-SHA256 over the raw request body with the key as secret.
 */
final class TelemetrySignature
{
    public const HEADER_FINGERPRINT = 'X-Storno-License-Fingerprint';
    public const HEADER_SIGNATURE = 'X-Storno-Signature';

    public static function fingerprint(string $licenseKey): string
    {
        return hash('sha256', 'storno-telemetry-fingerprint:' . $licenseKey);
    }

    public static function sign(string $licenseKey, string $rawBody): string
    {
        return hash_hmac('sha256', $rawBody, $licenseKey);
    }
}
