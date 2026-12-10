<?php

namespace App\Service\Telemetry;

use App\Service\LicenseValidationService;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * What this install is for telemetry: whether reporting is on, whether it is the SaaS that
 * collects reports, which edition it reports as, and its random instance id.
 */
class InstanceTelemetry
{
    public const EDITION_COMMUNITY = 'community';
    public const EDITION_LICENSED = 'licensed';

    private const INSTANCE_ID_KEY = 'telemetry.instance_id';
    private const INSTANCE_TOKEN_KEY = 'telemetry.instance_token';

    public function __construct(
        private readonly Connection $connection,
        private readonly LicenseValidationService $licenseValidation,
        private readonly string $stripeSecretKey,
        private readonly bool $enabled,
        private readonly ?string $url,
    ) {}

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /** The SaaS: a Stripe key and no license key. Every other install reports to it. */
    public function isCollector(): bool
    {
        return $this->stripeSecretKey !== '' && !$this->licenseValidation->isSelfHosted();
    }

    public function getEdition(): string
    {
        return $this->licenseValidation->isSelfHosted() ? self::EDITION_LICENSED : self::EDITION_COMMUNITY;
    }

    public function getUrl(): string
    {
        return rtrim($this->url ?: 'https://api.storno.ro', '/');
    }

    /** Random, created on first use and kept in app_setting. It is derived from nothing on the host. */
    public function getInstanceId(): string
    {
        $read = fn (): string|false => $this->connection->fetchOne(
            'SELECT setting_value FROM app_setting WHERE setting_key = :key',
            ['key' => self::INSTANCE_ID_KEY],
        );

        $id = $read();
        if ($id === false) {
            // INSERT IGNORE so two first calls at once end up with the same id.
            $this->connection->executeStatement(
                'INSERT IGNORE INTO app_setting (setting_key, setting_value) VALUES (:key, :value)',
                ['key' => self::INSTANCE_ID_KEY, 'value' => Uuid::v4()->toRfc4122()],
            );
            $id = $read();
        }

        return (string) $id;
    }

    /** The token the SaaS handed out on the first report, null until then. */
    public function getToken(): ?string
    {
        $token = $this->connection->fetchOne(
            'SELECT setting_value FROM app_setting WHERE setting_key = :key',
            ['key' => self::INSTANCE_TOKEN_KEY],
        );

        return $token === false ? null : (string) $token;
    }

    public function saveToken(string $token): void
    {
        $this->connection->executeStatement(
            'INSERT INTO app_setting (setting_key, setting_value) VALUES (:key, :value) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
            ['key' => self::INSTANCE_TOKEN_KEY, 'value' => $token],
        );
    }
}
