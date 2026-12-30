<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Organization;
use App\Repository\CompanyRepository;
use App\Repository\OrganizationMembershipRepository;
use App\Repository\OrganizationRepository;
use App\Service\JwtLicenseDecoder;
use App\Service\LicenseManager;
use App\Service\LicenseValidationService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A self-hosted instance with a JWT licence asks the SaaS during app:license:sync whether the
 * licence key behind the token (claim `jti`) is still active. Revoked or unknown keys fall back
 * to Starter; an unreachable server keeps the plan from the token, which is the point of an
 * offline licence. Tokens without `jti` predate the check and stay offline-only.
 */
class LicenseJwtRevocationTest extends TestCase
{
    private const TOKEN = 'eyJhbGciOiJSUzI1NiJ9.payload.signature';
    private const KEY_ID = '01900000-0000-7000-8000-000000000001';

    /** @var list<array{method: string, url: string, body: string}> */
    private array $requests = [];

    public function testRevokedKeyFallsBackToStarter(): void
    {
        $org = $this->org();
        $service = $this->service($org, $this->claims(), new MockResponse('{"active":false}', ['http_code' => 200]));

        $service->syncLicense();

        $this->assertSame(LicenseManager::PLAN_STARTER, $org->getPlan());
        $this->assertCount(1, $this->requests);
        $this->assertSame('POST', $this->requests[0]['method']);
        $this->assertSame('https://saas.example/api/v1/licensing/jwt-status', $this->requests[0]['url']);
        $this->assertSame(['token' => self::TOKEN], json_decode($this->requests[0]['body'], true));

        $this->assertTrue($service->validateJwtLicense()['_revoked'] ?? false, 'request paths see the revocation');
        $this->assertFalse($service->validate()['valid']);
    }

    public function testRevocationIsRememberedWithoutAskingAgain(): void
    {
        $org = $this->org();
        $this->service($org, $this->claims(), new MockResponse('{"active":false}', ['http_code' => 200]))->syncLicense();

        // A new process (web request, worker) reads the stored marker, no network call.
        $fresh = $this->service($org, $this->claims());
        $this->assertTrue($fresh->validateJwtLicense()['_revoked'] ?? false);
        $this->assertSame([], array_slice($this->requests, 1));

        $manager = new LicenseManager(
            $this->createMock(CompanyRepository::class),
            $this->createMock(OrganizationMembershipRepository::class),
            $fresh,
            '',
        );
        $this->assertSame(LicenseManager::PLAN_STARTER, $manager->getEffectivePlan($org));
    }

    public function testUnreachableServerKeepsThePlanFromTheToken(): void
    {
        $org = $this->org();
        $service = $this->service($org, $this->claims(), new MockResponse('', ['error' => 'connection refused']));

        $service->syncLicense();

        $this->assertSame(LicenseManager::PLAN_BUSINESS, $org->getPlan());
        $this->assertFalse($service->validateJwtLicense()['_revoked'] ?? false);
    }

    public function testServerErrorKeepsThePlanFromTheToken(): void
    {
        $org = $this->org();
        $service = $this->service($org, $this->claims(), new MockResponse('{"error":"busy"}', ['http_code' => 503]));

        $service->syncLicense();

        $this->assertSame(LicenseManager::PLAN_BUSINESS, $org->getPlan());
    }

    public function testActiveKeyKeepsThePlanAndClearsAnOldMarker(): void
    {
        $org = $this->org();
        $org->setSettings(['license_jwt_revoked_jti' => self::KEY_ID]);
        $service = $this->service($org, $this->claims(), new MockResponse('{"active":true}', ['http_code' => 200]));

        $service->syncLicense();

        $this->assertSame(LicenseManager::PLAN_BUSINESS, $org->getPlan());
        $this->assertArrayNotHasKey('license_jwt_revoked_jti', $org->getSettings());
        $this->assertFalse($service->validateJwtLicense()['_revoked'] ?? false);
    }

    public function testLegacyTokenWithoutKeyIdIsNotChecked(): void
    {
        $org = $this->org();
        $claims = $this->claims();
        unset($claims['jti']);
        $service = $this->service($org, $claims, new MockResponse('{"active":false}', ['http_code' => 200]));

        $service->syncLicense();

        $this->assertSame(LicenseManager::PLAN_BUSINESS, $org->getPlan());
        $this->assertSame([], $this->requests);
    }

    public function testNoNetworkCallOutsideSync(): void
    {
        $org = $this->org();
        $service = $this->service($org, $this->claims(), new MockResponse('{"active":false}', ['http_code' => 200]));

        $service->validateJwtLicense();
        $service->validate();

        $this->assertSame([], $this->requests);
    }

    /** @return array<string, mixed> */
    private function claims(): array
    {
        return [
            'iss' => 'storno.ro',
            'sub' => '01900000-0000-7000-8000-0000000000aa',
            'jti' => self::KEY_ID,
            'plan' => LicenseManager::PLAN_BUSINESS,
            'features' => [],
            'orgName' => 'Exemplu Test SRL',
            'iat' => time(),
            'exp' => time() + 365 * 86400,
        ];
    }

    private function org(): Organization
    {
        $org = new Organization();
        $org->setName('Exemplu Test SRL');
        $org->setSlug('exemplu-test');
        $org->setPlan(LicenseManager::PLAN_BUSINESS);

        return $org;
    }

    /** @param array<string, mixed> $claims */
    private function service(Organization $org, array $claims, MockResponse ...$responses): LicenseValidationService
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'body' => (string) ($options['body'] ?? '')];
            if ($responses === []) {
                throw new TransportException('no response queued');
            }

            return array_shift($responses);
        });

        $orgs = $this->createMock(OrganizationRepository::class);
        $orgs->method('findAll')->willReturn([$org]);

        $decoder = $this->createMock(JwtLicenseDecoder::class);
        $decoder->method('isJwtLicense')->willReturn(true);
        $decoder->method('decode')->willReturn($claims);

        return new LicenseValidationService(
            $http,
            $orgs,
            $this->createMock(CompanyRepository::class),
            $this->createMock(EntityManagerInterface::class),
            new ArrayAdapter(),
            new NullLogger(),
            $decoder,
            self::TOKEN,
            'https://saas.example',
            'https://self.example',
        );
    }
}
