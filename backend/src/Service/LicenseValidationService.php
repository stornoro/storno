<?php

namespace App\Service;

use App\Entity\Organization;
use App\Repository\CompanyRepository;
use App\Repository\OrganizationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Self-hosted license client — validates the license key and syncs the plan.
 *
 * JWT licenses are validated offline (RSA signature verification). The one network call
 * for a JWT is in syncLicense(): it asks the SaaS whether the licence key behind the token
 * (claim `jti`) was revoked, and stores a revoked answer on the organizations so request
 * paths read it from the database.
 * Legacy hex keys validate against the SaaS server with a 7-day cache grace period.
 *
 * Only active when LICENSE_KEY is set (self-hosted mode).
 * When empty (SaaS mode), all methods are no-ops.
 */
class LicenseValidationService implements ResetInterface
{
    private const CACHE_KEY = 'license_validation';
    private const VERSION_CACHE_KEY = 'version_check';
    private const CACHE_TTL = 86400; // 24 hours
    private const VERSION_CACHE_TTL = 21600; // 6 hours
    private const GRACE_PERIOD = 604800; // 7 days

    /** Organization settings key holding the `jti` of a JWT licence the SaaS reported as revoked. */
    public const SETTING_REVOKED_JTI = 'license_jwt_revoked_jti';

    private const JWT_KEY_ACTIVE = 'active';
    private const JWT_KEY_REVOKED = 'revoked';
    private const JWT_KEY_UNREACHABLE = 'unreachable';

    private ?array $jwtCache = null;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly OrganizationRepository $organizationRepository,
        private readonly CompanyRepository $companyRepository,
        private readonly EntityManagerInterface $em,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
        private readonly JwtLicenseDecoder $jwtDecoder,
        private readonly string $licenseKey,
        private readonly string $licenseServerUrl,
        private readonly string $frontendUrl,
    ) {}

    /**
     * Drop the memoized JWT claims, so a long-running worker picks up a revocation stored
     * by app:license:sync after the next message.
     */
    public function reset(): void
    {
        $this->jwtCache = null;
    }

    /**
     * Is this instance running in self-hosted mode?
     */
    public function isSelfHosted(): bool
    {
        return !empty($this->licenseKey);
    }

    /**
     * Fingerprint and HMAC-SHA256 of a telemetry request body, for the headers the SaaS checks.
     * Only a legacy (non-JWT) key can be checked there; the key itself is never returned.
     *
     * @return array<string, string> request headers, empty when there is no such key
     */
    public function signTelemetryBody(string $rawBody): array
    {
        if (!$this->isSelfHosted() || $this->isJwtLicense()) {
            return [];
        }

        return [
            Telemetry\TelemetrySignature::HEADER_FINGERPRINT => Telemetry\TelemetrySignature::fingerprint($this->licenseKey),
            Telemetry\TelemetrySignature::HEADER_SIGNATURE => Telemetry\TelemetrySignature::sign($this->licenseKey, $rawBody),
        ];
    }

    /**
     * Is the license key a JWT (offline) license?
     */
    public function isJwtLicense(): bool
    {
        return $this->isSelfHosted() && $this->jwtDecoder->isJwtLicense($this->licenseKey);
    }

    /**
     * Validate a JWT license offline. Returns decoded claims or null.
     * Result is memoized per request to avoid repeated RSA verification.
     */
    public function validateJwtLicense(): ?array
    {
        if ($this->jwtCache !== null) {
            return $this->jwtCache ?: null;
        }

        if (!$this->isJwtLicense()) {
            $this->jwtCache = [];
            return null;
        }

        $claims = $this->jwtDecoder->decode($this->licenseKey);
        if (!$claims) {
            $this->logger->warning('JWT license validation failed — invalid signature or malformed token', [
                'reason' => 'invalid_signature_or_format',
                'timestamp' => (new \DateTimeImmutable())->format('c'),
            ]);
            $this->jwtCache = [];
            return null;
        }

        // Log expired JWT licenses at WARNING level with full context
        if ($claims['_expired'] ?? false) {
            $this->logger->warning('JWT license validation failed — license has expired', [
                'reason' => 'expired',
                'organizationId' => $claims['sub'] ?? null,
                'organizationName' => $claims['orgName'] ?? null,
                'plan' => $claims['plan'] ?? 'unknown',
                'expiredAt' => isset($claims['exp']) ? date('c', (int) $claims['exp']) : null,
                'timestamp' => (new \DateTimeImmutable())->format('c'),
            ]);
        }

        // Revoked on the SaaS, as recorded by the last app:license:sync (local read, no network)
        if (\is_string($claims['jti'] ?? null) && $this->isJtiMarkedRevoked($claims['jti'])) {
            $claims['_revoked'] = true;
            $this->logger->warning('JWT license validation failed: license key revoked on the server', [
                'reason' => 'revoked',
                'licenseKeyId' => $claims['jti'],
                'organizationId' => $claims['sub'] ?? null,
            ]);
        }

        $this->logger->info('JWT license validated offline', [
            'plan' => $claims['plan'] ?? 'unknown',
            'orgName' => $claims['orgName'] ?? null,
            'expired' => $claims['_expired'] ?? false,
            'revoked' => $claims['_revoked'] ?? false,
        ]);

        $this->jwtCache = $claims;
        return $claims;
    }

    /**
     * Get the SaaS billing URL (for redirecting self-hosted users to upgrade).
     */
    public function getBillingUrl(): ?string
    {
        if (!$this->isSelfHosted()) {
            return null;
        }

        $cached = $this->getCachedLicense();
        return $cached['billingUrl'] ?? ($this->licenseServerUrl . '/settings/billing');
    }

    /**
     * Validate the license key against the SaaS server.
     * For JWT licenses, validates offline instead of phoning home.
     * Returns the license data or null on failure.
     */
    public function validate(): ?array
    {
        if (!$this->isSelfHosted()) {
            return null;
        }

        // JWT licenses are validated offline — no phone-home
        if ($this->isJwtLicense()) {
            $claims = $this->validateJwtLicense();
            if (!$claims) {
                return null;
            }

            $result = [
                'valid' => !($claims['_expired'] ?? false) && !($claims['_revoked'] ?? false),
                'plan' => $claims['plan'] ?? LicenseManager::PLAN_STARTER,
                'features' => $claims['features'] ?? [],
                'organizationId' => $claims['sub'] ?? null,
                'organizationName' => $claims['orgName'] ?? null,
            ];
            if ($claims['_revoked'] ?? false) {
                $result['error'] = 'The license key this JWT was issued from has been revoked.';
            } elseif ($claims['_expired'] ?? false) {
                $result['error'] = 'The JWT license has expired.';
            }

            return $result;
        }

        try {
            $response = $this->httpClient->request('POST', $this->licenseServerUrl . '/api/v1/licensing/validate', [
                'json' => [
                    'licenseKey' => $this->licenseKey,
                    'instanceUrl' => $this->frontendUrl,
                    'metrics' => $this->getInstanceMetrics(),
                ],
                'timeout' => 10,
            ]);

            if ($response->getStatusCode() !== 200) {
                $body = json_decode($response->getContent(false), true);
                $this->logger->warning('License validation failed — server rejected the license key', [
                    'reason' => 'server_rejection',
                    'httpStatus' => $response->getStatusCode(),
                    'error' => $body['error'] ?? 'Unknown error',
                    'timestamp' => (new \DateTimeImmutable())->format('c'),
                ]);

                // 401/403 with valid=false is the server's verdict (revoked or unknown key,
                // inactive organization, plan without self-hosting), not an outage: drop the
                // cached answer so the grace period does not keep a revoked key alive.
                if (\in_array($response->getStatusCode(), [401, 403], true) && \is_array($body) && ($body['valid'] ?? null) === false) {
                    $this->cache->delete(self::CACHE_KEY);

                    return [
                        'valid' => false,
                        'rejected' => true,
                        'error' => $body['error'] ?? 'License key rejected',
                    ];
                }

                return $this->getCachedLicenseWithGrace();
            }

            $data = $response->toArray();

            if ($data['valid'] ?? false) {
                // Cache the successful response
                $this->cache->delete(self::CACHE_KEY);
                $this->cache->get(self::CACHE_KEY, function (ItemInterface $item) use ($data) {
                    $item->expiresAfter(self::GRACE_PERIOD); // Store for grace period
                    return array_merge($data, ['cachedAt' => time()]);
                });

                $this->logger->info('License validated successfully', [
                    'plan' => $data['plan'],
                    'organizationName' => $data['organizationName'] ?? null,
                ]);
            }

            return $data;
        } catch (\Throwable $e) {
            $this->logger->error('License validation request failed', [
                'error' => $e->getMessage(),
            ]);

            return $this->getCachedLicenseWithGrace();
        }
    }

    /**
     * Validate and sync the plan to the local Organization entity.
     * Called on app startup and periodically by a scheduled command.
     */
    public function syncLicense(): void
    {
        if (!$this->isSelfHosted()) {
            return;
        }

        // JWT licenses: sync plan from claims; expired, invalid or revoked → starter fallback
        if ($this->isJwtLicense()) {
            $claims = $this->validateJwtLicense();
            $orgs = $this->organizationRepository->findAll();
            if (empty($orgs)) {
                return;
            }
            $org = $orgs[0];

            if ($claims && !($claims['_expired'] ?? false)) {
                $claims = $this->refreshJwtRevocation($claims, $orgs);
            }

            if ($claims && !($claims['_expired'] ?? false) && !($claims['_revoked'] ?? false)) {
                $plan = $claims['plan'] ?? LicenseManager::PLAN_STARTER;
                $org->setPlan($plan);
                $this->logger->info('JWT license synced', ['plan' => $plan]);
            } else {
                $org->setPlan(LicenseManager::PLAN_STARTER);
                $this->logger->warning('JWT license expired, invalid or revoked during sync, falling back to starter plan', [
                    'reason' => !$claims ? 'invalid_or_missing' : (($claims['_revoked'] ?? false) ? 'revoked' : 'expired'),
                    'organizationId' => (string) $org->getId(),
                    'timestamp' => (new \DateTimeImmutable())->format('c'),
                ]);
            }

            $this->em->flush();
            return;
        }

        $data = $this->validate();

        // The server rejected the key (revoked, unknown, plan without self-hosting): every
        // organization drops to Starter, the same limits as an instance without a key.
        if ($data && ($data['rejected'] ?? false)) {
            foreach ($this->organizationRepository->findAll() as $org) {
                $org->setPlan(LicenseManager::PLAN_STARTER);
            }
            $this->em->flush();
            $this->logger->warning('License key rejected by the license server, falling back to Starter', [
                'error' => $data['error'] ?? null,
            ]);

            return;
        }

        // No answer and no cached one: keep the plan last confirmed by the server.
        if (!$data || !($data['valid'] ?? false)) {
            $this->logger->warning('License sync failed, the plan stays as last synced');
            return;
        }

        $orgs = $this->organizationRepository->findAll();
        if (empty($orgs)) {
            return;
        }

        $plan = $data['plan'] ?? LicenseManager::PLAN_EXPIRED;

        // Identify the licensed organization from server response
        $licensedOrgId = $data['organizationId'] ?? null;
        $licensedOrg = null;

        if ($licensedOrgId) {
            foreach ($orgs as $org) {
                if ((string) $org->getId() === $licensedOrgId) {
                    $licensedOrg = $org;
                    break;
                }
            }
        }

        // Fall back to first org if server didn't specify (backwards compat)
        if (!$licensedOrg) {
            $licensedOrg = $orgs[0];
        }

        // Force-correct the licensed org's plan to match server response (tamper detection)
        $licensedOrg->setPlan($plan);

        // Sync subscription status for display purposes
        if (isset($data['currentPeriodEnd'])) {
            $licensedOrg->setCurrentPeriodEnd(new \DateTimeImmutable($data['currentPeriodEnd']));
        }

        // Downgrade ALL other organizations to free
        foreach ($orgs as $org) {
            if ($org !== $licensedOrg && $org->getPlan() !== LicenseManager::PLAN_EXPIRED) {
                $this->logger->warning('Downgrading unauthorized organization to free plan', [
                    'organization' => (string) $org->getId(),
                    'previousPlan' => $org->getPlan(),
                ]);
                $org->setPlan(LicenseManager::PLAN_EXPIRED);
            }
        }

        $this->em->flush();

        $this->logger->info('License synced to local organization', [
            'organization' => (string) $licensedOrg->getId(),
            'plan' => $plan,
        ]);
    }

    /**
     * Ask the SaaS whether the licence key behind the JWT is still active and record the
     * answer on every organization, where request paths read it. Only syncLicense() calls
     * this. Tokens without `jti` were issued before the check existed and stay offline-only.
     * When the server cannot be reached the stored state stays as it is: the plan from the
     * token keeps working, and an earlier revocation is not lifted.
     *
     * @param array<string, mixed>  $claims
     * @param list<Organization>    $orgs
     *
     * @return array<string, mixed> the claims, with `_revoked` set from the stored state
     */
    private function refreshJwtRevocation(array $claims, array $orgs): array
    {
        $jti = $claims['jti'] ?? null;
        if (!\is_string($jti) || $jti === '') {
            $this->logger->info('JWT license has no key id (issued before revocation checks), validated offline only');

            return $claims;
        }

        $status = $this->fetchJwtKeyStatus();

        if ($status === self::JWT_KEY_UNREACHABLE) {
            return $claims;
        }

        foreach ($orgs as $org) {
            $settings = $org->getSettings();
            if ($status === self::JWT_KEY_REVOKED) {
                $settings[self::SETTING_REVOKED_JTI] = $jti;
            } else {
                unset($settings[self::SETTING_REVOKED_JTI]);
            }
            if ($settings !== $org->getSettings()) {
                $org->setSettings($settings);
            }
        }

        if ($status === self::JWT_KEY_REVOKED) {
            $claims['_revoked'] = true;
            $this->logger->warning('JWT license key revoked on the server', ['licenseKeyId' => $jti]);
        } else {
            unset($claims['_revoked']);
        }

        // Later reads in this process (validate(), the plan) see the new state.
        $this->jwtCache = $claims;

        return $claims;
    }

    /**
     * POST the token to the SaaS. Only a 200 answer counts; anything else (timeout, 429,
     * 5xx, a server without a signing key) means the server could not answer.
     */
    private function fetchJwtKeyStatus(): string
    {
        try {
            $response = $this->httpClient->request('POST', $this->licenseServerUrl . '/api/v1/licensing/jwt-status', [
                'json' => ['token' => $this->licenseKey],
                'timeout' => 10,
            ]);

            $httpStatus = $response->getStatusCode();
            if ($httpStatus !== 200) {
                $this->logger->warning('JWT license status check failed, keeping the plan from the token', [
                    'reason' => 'server_error',
                    'httpStatus' => $httpStatus,
                ]);

                return self::JWT_KEY_UNREACHABLE;
            }

            $data = $response->toArray(false);
            if (!\array_key_exists('active', $data) || !\is_bool($data['active'])) {
                $this->logger->warning('JWT license status check returned an unexpected body, keeping the plan from the token', [
                    'reason' => 'bad_response',
                ]);

                return self::JWT_KEY_UNREACHABLE;
            }

            return $data['active'] ? self::JWT_KEY_ACTIVE : self::JWT_KEY_REVOKED;
        } catch (\Throwable $e) {
            $this->logger->warning('JWT license status check failed, server unreachable, keeping the plan from the token', [
                'reason' => 'unreachable',
                'error' => $e->getMessage(),
            ]);

            return self::JWT_KEY_UNREACHABLE;
        }
    }

    /**
     * Did an earlier app:license:sync record this `jti` as revoked? Reads the database only.
     */
    private function isJtiMarkedRevoked(string $jti): bool
    {
        try {
            foreach ($this->organizationRepository->findAll() as $org) {
                if (($org->getSettings()[self::SETTING_REVOKED_JTI] ?? null) === $jti) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('Could not read the stored JWT license revocation', ['error' => $e->getMessage()]);
        }

        return false;
    }

    /**
     * Check if a newer version of Storno.ro is available.
     * Fetches from the SaaS server and caches for 6 hours.
     */
    public function checkForUpdate(): ?array
    {
        $projectDir = dirname(__DIR__, 2);
        $versionFile = $projectDir . '/VERSION.txt';
        $currentVersion = is_file($versionFile) ? trim(file_get_contents($versionFile)) : 'unknown';
        try {
            return $this->cache->get(self::VERSION_CACHE_KEY, function (ItemInterface $item) use ($currentVersion) {
                $item->expiresAfter(self::VERSION_CACHE_TTL);

                try {
                    $response = $this->httpClient->request('GET', $this->licenseServerUrl . '/api/v1/version', [
                        'timeout' => 5,
                    ]);

                    if ($response->getStatusCode() !== 200) {
                        // Return current-only info on failure
                        return [
                            'currentVersion' => $currentVersion,
                            'latestVersion' => $currentVersion,
                            'updateAvailable' => false,
                            'downloadUrl' => null,
                        ];
                    }

                    $data = $response->toArray();
                    $latestVersion = $data['version'] ?? $currentVersion;

                    return [
                        'currentVersion' => $currentVersion,
                        'latestVersion' => $latestVersion,
                        'updateAvailable' => version_compare($latestVersion, $currentVersion, '>'),
                        'downloadUrl' => $data['downloadUrl'] ?? null,
                    ];
                } catch (\Throwable $e) {
                    $this->logger->warning('Version check failed', ['error' => $e->getMessage()]);

                    return [
                        'currentVersion' => $currentVersion,
                        'latestVersion' => $currentVersion,
                        'updateAvailable' => false,
                        'downloadUrl' => null,
                    ];
                }
            });
        } catch (\Throwable $e) {
            $this->logger->error('Version check cache error', ['error' => $e->getMessage()]);

            return [
                'currentVersion' => $currentVersion,
                'latestVersion' => $currentVersion,
                'updateAvailable' => false,
                'downloadUrl' => null,
            ];
        }
    }

    /**
     * Collect instance metrics to report to the SaaS server.
     */
    public function getInstanceMetrics(): array
    {
        $conn = $this->em->getConnection();

        $orgCount = (int) $conn->fetchOne('SELECT COUNT(*) FROM organization');
        $userCount = (int) $conn->fetchOne('SELECT COUNT(*) FROM user WHERE active = 1');
        $companyCount = (int) $conn->fetchOne('SELECT COUNT(*) FROM company');

        $firstOfMonth = (new \DateTimeImmutable('first day of this month'))->format('Y-m-d');
        $invoicesThisMonth = (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM invoice WHERE created_at >= :since',
            ['since' => $firstOfMonth]
        );

        return [
            'orgCount' => $orgCount,
            'userCount' => $userCount,
            'companyCount' => $companyCount,
            'invoicesThisMonth' => $invoicesThisMonth,
        ];
    }

    /**
     * Get cached license data, or null if cache is expired (beyond grace period).
     */
    private function getCachedLicense(): ?array
    {
        try {
            return $this->cache->get(self::CACHE_KEY, function () {
                return null;
            });
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Get cached license if within grace period, otherwise null.
     */
    private function getCachedLicenseWithGrace(): ?array
    {
        $cached = $this->getCachedLicense();
        if (!$cached) {
            return null;
        }

        $cachedAt = $cached['cachedAt'] ?? 0;
        if (time() - $cachedAt > self::GRACE_PERIOD) {
            $this->logger->warning('License cache expired beyond grace period');
            return null;
        }

        $this->logger->info('Using cached license data (server unreachable)', [
            'plan' => $cached['plan'] ?? 'unknown',
            'cachedAt' => date('c', $cachedAt),
        ]);

        return $cached;
    }
}
