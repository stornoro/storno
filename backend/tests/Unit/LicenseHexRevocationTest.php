<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Organization;
use App\Repository\CompanyRepository;
use App\Repository\OrganizationRepository;
use App\Command\LicenseSyncCommand;
use App\Service\JwtLicenseDecoder;
use App\Service\LicenseManager;
use App\Service\LicenseValidationService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A self-hosted instance with a hex licence key: a key the server rejects (revoked, unknown,
 * plan without self-hosting) drops the instance to Starter at the next sync, even when an
 * earlier valid answer is still cached. An outage keeps the plan last confirmed.
 */
class LicenseHexRevocationTest extends TestCase
{
    private const KEY = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

    public function testRevokedKeyFallsBackToStarterDespiteTheCachedAnswer(): void
    {
        $org = (new Organization())->setPlan(LicenseManager::PLAN_BUSINESS);
        $cache = new ArrayAdapter();

        $this->service($org, $cache, new MockResponse('{"valid":true,"plan":"business"}', ['http_code' => 200]))->syncLicense();
        $this->assertSame(LicenseManager::PLAN_BUSINESS, $org->getPlan());

        $this->service($org, $cache, new MockResponse('{"valid":false,"error":"Invalid or revoked license key"}', ['http_code' => 401]))->syncLicense();
        $this->assertSame(LicenseManager::PLAN_STARTER, $org->getPlan());
    }

    public function testPlanWithoutSelfHostingFallsBackToStarter(): void
    {
        $org = (new Organization())->setPlan(LicenseManager::PLAN_BUSINESS);

        $this->service($org, new ArrayAdapter(), new MockResponse('{"valid":false,"error":"no self-hosting"}', ['http_code' => 403]))->syncLicense();

        $this->assertSame(LicenseManager::PLAN_STARTER, $org->getPlan());
    }

    public function testTheSyncCommandAppliesTheFallbackForARevokedKey(): void
    {
        // The scheduled path: app:license:sync, not a direct syncLicense() call.
        $org = (new Organization())->setPlan(LicenseManager::PLAN_BUSINESS);
        $rejected = '{"valid":false,"error":"Invalid or revoked license key"}';
        $service = $this->service($org, new ArrayAdapter(), new MockResponse($rejected, ['http_code' => 401]), new MockResponse($rejected, ['http_code' => 401]));

        $tester = new CommandTester(new LicenseSyncCommand($service));

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertSame(LicenseManager::PLAN_STARTER, $org->getPlan());
    }

    public function testServerErrorKeepsThePlan(): void
    {
        $org = (new Organization())->setPlan(LicenseManager::PLAN_BUSINESS);

        $this->service($org, new ArrayAdapter(), new MockResponse('oops', ['http_code' => 502]))->syncLicense();

        $this->assertSame(LicenseManager::PLAN_BUSINESS, $org->getPlan());
    }

    public function testRateLimitKeepsThePlan(): void
    {
        $org = (new Organization())->setPlan(LicenseManager::PLAN_BUSINESS);

        $this->service($org, new ArrayAdapter(), new MockResponse('{"error":"Too many requests."}', ['http_code' => 429]))->syncLicense();

        $this->assertSame(LicenseManager::PLAN_BUSINESS, $org->getPlan());
    }

    private function service(Organization $org, ArrayAdapter $cache, MockResponse ...$responses): LicenseValidationService
    {
        $orgs = $this->createMock(OrganizationRepository::class);
        $orgs->method('findAll')->willReturn([$org]);

        $decoder = $this->createMock(JwtLicenseDecoder::class);
        $decoder->method('isJwtLicense')->willReturn(false);

        $conn = $this->createMock(\Doctrine\DBAL\Connection::class);
        $conn->method('fetchOne')->willReturn(0);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($conn);

        return new LicenseValidationService(
            new MockHttpClient($responses),
            $orgs,
            $this->createMock(CompanyRepository::class),
            $em,
            $cache,
            new NullLogger(),
            $decoder,
            self::KEY,
            'https://saas.example',
            'https://self.example',
        );
    }
}
