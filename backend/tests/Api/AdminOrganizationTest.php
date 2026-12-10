<?php

namespace App\Tests\Api;

use App\Entity\Company;
use App\Entity\EmailLog;
use App\Entity\LicenseKey;
use App\Entity\Organization;
use App\Entity\OrganizationMembership;
use App\Entity\User;
use App\Enum\OrganizationRole;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/** Admin organization list filters and support fields, the PATCH trial extension and the email log organization filter. */
class AdminOrganizationTest extends ApiTestCase
{
    private const SLUG_PREFIX = 'admin-orgs-test-';
    private const EMAIL_DOMAIN = '@admin-orgs-test.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    private function db(): Connection
    {
        return static::getContainer()->get('doctrine')->getConnection();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function cleanUp(): void
    {
        $db = $this->db();
        $orgIds = $db->fetchFirstColumn('SELECT id FROM organization WHERE slug LIKE ?', [self::SLUG_PREFIX . '%']);
        $db->executeStatement('DELETE FROM email_log WHERE to_email LIKE ?', ['%' . self::EMAIL_DOMAIN]);
        if ($orgIds) {
            $in = implode(',', array_fill(0, \count($orgIds), '?'));
            $db->executeStatement("DELETE FROM audit_log WHERE entity_type = 'Organization' AND entity_id IN ($in)", $orgIds);
            $db->executeStatement("DELETE FROM license_key WHERE organization_id IN ($in)", $orgIds);
            $db->executeStatement("DELETE FROM organization_membership WHERE organization_id IN ($in)", $orgIds);
            $db->executeStatement("DELETE FROM organization WHERE id IN ($in)", $orgIds);
        }
        $db->executeStatement('DELETE FROM user WHERE email LIKE ?', ['%' . self::EMAIL_DOMAIN]);
    }

    private function createOrg(string $name, string $plan, ?string $status, bool $active, ?\DateTimeImmutable $trialEndsAt): Organization
    {
        $org = (new Organization())
            ->setName($name)
            ->setSlug(self::SLUG_PREFIX . strtolower($name) . '-' . bin2hex(random_bytes(3)))
            ->setPlan($plan)
            ->setSubscriptionStatus($status)
            ->setIsActive($active)
            ->setTrialEndsAt($trialEndsAt);
        $this->em()->persist($org);
        $this->em()->flush();

        return $org;
    }

    private function createMember(Organization $org, string $localPart, OrganizationRole $role): User
    {
        $em = $this->em();
        $user = (new User())
            ->setEmail($localPart . self::EMAIL_DOMAIN)
            ->setPassword('not-used');
        $membership = (new OrganizationMembership())
            ->setUser($user)
            ->setOrganization($em->getReference(Organization::class, $org->getId()))
            ->setRole($role)
            ->setIsActive(true);
        $em->persist($user);
        $em->persist($membership);
        $em->flush();

        return $user;
    }

    /** @return array{0: Organization, 1: Organization, 2: Organization} */
    private function createThreeOrgs(): array
    {
        $alpha = $this->createOrg('Alpha', 'starter', 'active', true, null);
        $beta = $this->createOrg('Beta', 'business', 'past_due', false, new \DateTimeImmutable('-1 day'));
        $gamma = $this->createOrg('Gamma', 'freemium', null, true, new \DateTimeImmutable('+5 days'));

        $beta->setSettings(['dunning_failed_at' => '2026-11-01T10:00:00+00:00', 'dunning_attempt_1_sent' => true]);
        $beta->setEarlyAdopterDiscount(true);
        $key = (new LicenseKey())->setOrganization($beta)->setInstanceName('Test instance');
        $this->em()->persist($key);
        $this->em()->flush();

        $this->createMember($alpha, 'owner-alpha', OrganizationRole::OWNER);

        return [$alpha, $beta, $gamma];
    }

    /** @return list<string> names of the test organizations the list returns for the query */
    private function listNames(string $query): array
    {
        $data = $this->apiGet('/api/v1/admin/organizations?search=' . self::SLUG_PREFIX . '&' . $query);
        $this->assertResponseIsSuccessful();

        return array_column($data['data'], 'name');
    }

    public function testListFilters(): void
    {
        $this->createThreeOrgs();
        $this->login('superadmin@storno.ro');

        $this->assertSame(['Beta'], $this->listNames('plan=business'));
        $this->assertSame(['Alpha'], $this->listNames('status=active'));
        $this->assertSame(['Gamma'], $this->listNames('status=none'));
        $this->assertSame(['Beta'], $this->listNames('active=0'));
        $this->assertSame(['Alpha', 'Gamma'], $this->listNames('active=1&sort=name&order=asc'));
        $this->assertSame(['Gamma'], $this->listNames('trial=active'));
        $this->assertSame(['Beta'], $this->listNames('trial=expired'));
        $this->assertSame(['Gamma', 'Beta', 'Alpha'], $this->listNames('sort=name&order=desc'));

        $data = $this->apiGet('/api/v1/admin/organizations?search=' . self::SLUG_PREFIX . '&plan=business');
        $this->assertSame(1, $data['total']);
    }

    public function testListRejectsUnknownFilterValues(): void
    {
        $this->login('superadmin@storno.ro');

        foreach (['sort=plan', 'order=sideways', 'active=yes', 'trial=soon'] as $query) {
            $this->apiGet('/api/v1/admin/organizations?' . $query);
            $this->assertResponseStatusCodeSame(400, $query);
        }
    }

    public function testListCarriesSupportFields(): void
    {
        [$alpha, $beta] = $this->createThreeOrgs();
        $this->login('superadmin@storno.ro');

        $data = $this->apiGet('/api/v1/admin/organizations?search=' . self::SLUG_PREFIX . '&sort=name&order=asc');
        $rows = array_column($data['data'], null, 'name');

        $this->assertSame('owner-alpha' . self::EMAIL_DOMAIN, $rows['Alpha']['ownerEmail']);
        $this->assertSame(1, $rows['Alpha']['memberCount']);
        $this->assertSame(0, $rows['Alpha']['companyCount']);
        $this->assertSame(0, $rows['Alpha']['invoiceUsage']['used']);
        $this->assertIsInt($rows['Alpha']['invoiceUsage']['limit']);
        $this->assertFalse($rows['Alpha']['hasLicenseKey']);
        $this->assertNull($rows['Alpha']['dunningFailedAt']);

        $this->assertTrue($rows['Beta']['hasLicenseKey']);
        $this->assertTrue($rows['Beta']['earlyAdopterDiscount']);
        $this->assertSame('past_due', $rows['Beta']['subscriptionStatus']);
        $this->assertNotNull($rows['Beta']['dunningFailedAt']);
        $this->assertNull($rows['Beta']['ownerEmail']);
    }

    public function testListInvoiceUsageMatchesDetail(): void
    {
        $this->login('superadmin@storno.ro');

        // A fixture organization with companies; the grouped page query must count like the single-org one.
        // Fixture organizations are the oldest.
        $data = $this->apiGet('/api/v1/admin/organizations?limit=20&sort=createdAt&order=asc');
        $withCompanies = array_values(array_filter($data['data'], fn (array $o) => $o['companyCount'] > 0));
        $this->assertNotEmpty($withCompanies);

        foreach (\array_slice($withCompanies, 0, 3) as $row) {
            $detail = $this->apiGet('/api/v1/admin/organizations/' . $row['id']);
            $this->assertSame($detail['usage']['invoices']['used'], $row['invoiceUsage']['used']);
            $this->assertSame($detail['usage']['invoices']['limit'], $row['invoiceUsage']['limit']);
        }
    }

    public function testDetailCarriesSupportFields(): void
    {
        [, $beta] = $this->createThreeOrgs();
        $this->createMember($beta, 'owner-beta', OrganizationRole::OWNER);
        $this->login('superadmin@storno.ro');

        $data = $this->apiGet('/api/v1/admin/organizations/' . $beta->getId());
        $this->assertResponseIsSuccessful();

        $this->assertSame('owner-beta' . self::EMAIL_DOMAIN, $data['ownerEmail']);
        $this->assertTrue($data['earlyAdopterDiscount']);
        $this->assertSame('2026-11-01T10:00:00+00:00', $data['dunning']['failedAt']);
        $this->assertSame(1, $data['dunning']['attemptsSent']);
        $this->assertArrayHasKey('invoices', $data['usage']);
        $this->assertArrayHasKey('effectivePlan', $data);
        $this->assertArrayHasKey('billingInterval', $data);

        $this->assertCount(1, $data['licenseKeys']);
        $key = $data['licenseKeys'][0];
        $this->assertSame('Test instance', $key['instanceName']);
        $this->assertArrayHasKey('plan', $key);
        $this->assertArrayHasKey('lastValidatedAt', $key);
        $this->assertArrayNotHasKey('licenseKey', $key);
        $this->assertStringNotContainsString(
            $this->db()->fetchOne('SELECT license_key FROM license_key WHERE organization_id = ?', [(string) $beta->getId()]),
            $this->client->getResponse()->getContent(),
        );
    }

    public function testPatchExtendsTrialAndWritesAuditRow(): void
    {
        [$alpha] = $this->createThreeOrgs();
        $this->login('superadmin@storno.ro');
        $newEnd = (new \DateTimeImmutable('+30 days'))->format('Y-m-d');

        $data = $this->apiPatch('/api/v1/admin/organizations/' . $alpha->getId(), ['trialEndsAt' => $newEnd]);
        $this->assertResponseIsSuccessful();
        $this->assertStringStartsWith($newEnd . 'T23:59:59', $data['trialEndsAt']);
        $this->assertNull($data['changes']['trialEndsAt']['old']);
        $this->assertArrayHasKey('warnings', $data);
        $this->assertArrayHasKey('effectivePlan', $data);

        $row = $this->db()->fetchAssociative(
            "SELECT a.action, a.changes, u.email FROM audit_log a JOIN user u ON u.id = a.user_id
             WHERE a.action = 'admin.update_organization' AND a.entity_type = 'Organization' AND a.entity_id = ?",
            [(string) $alpha->getId()],
        );
        $this->assertSame('admin.update_organization', $row['action']);
        $this->assertSame('superadmin@storno.ro', $row['email']);
        $changes = json_decode($row['changes'], true);
        $this->assertNull($changes['trialEndsAt']['old']);
        $this->assertStringStartsWith($newEnd, $changes['trialEndsAt']['new']);
        $this->assertSame('superadmin@storno.ro', $changes['adminEmail']);

        // null clears the trial, and the audit row keeps the date it had.
        $cleared = $this->apiPatch('/api/v1/admin/organizations/' . $alpha->getId(), ['trialEndsAt' => null]);
        $this->assertResponseIsSuccessful();
        $this->assertNull($cleared['trialEndsAt']);
        $this->assertStringStartsWith($newEnd, $cleared['changes']['trialEndsAt']['old']);
        $this->assertSame(2, (int) $this->db()->fetchOne(
            "SELECT COUNT(*) FROM audit_log WHERE action = 'admin.update_organization' AND entity_id = ?",
            [(string) $alpha->getId()],
        ));

        // A PATCH that changes nothing writes no row.
        $this->apiPatch('/api/v1/admin/organizations/' . $alpha->getId(), ['trialEndsAt' => null, 'isActive' => true]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(2, (int) $this->db()->fetchOne(
            "SELECT COUNT(*) FROM audit_log WHERE action = 'admin.update_organization' AND entity_id = ?",
            [(string) $alpha->getId()],
        ));
    }

    public function testPatchRefusesBadTrialDates(): void
    {
        [$alpha] = $this->createThreeOrgs();
        $this->login('superadmin@storno.ro');

        foreach ([(new \DateTimeImmutable('+2 years'))->format('Y-m-d'), 'next week', '2026-13-01', 42] as $value) {
            $data = $this->apiPatch('/api/v1/admin/organizations/' . $alpha->getId(), ['trialEndsAt' => $value]);
            $this->assertResponseStatusCodeSame(400, (string) $value);
            $this->assertArrayHasKey('error', $data);
        }

        $this->assertNull($this->db()->fetchOne('SELECT trial_ends_at FROM organization WHERE id = ?', [(string) $alpha->getId()]));
    }

    public function testPatchPlanValues(): void
    {
        [$alpha] = $this->createThreeOrgs();
        $this->login('superadmin@storno.ro');

        $data = $this->apiPatch('/api/v1/admin/organizations/' . $alpha->getId(), ['plan' => 'freemium']);
        $this->assertResponseIsSuccessful();
        $this->assertSame('freemium', $data['plan']);
        $this->assertSame(['old' => 'starter', 'new' => 'freemium'], $data['changes']['plan']);

        $data = $this->apiPatch('/api/v1/admin/organizations/' . $alpha->getId(), ['plan' => 'free']);
        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('freemium, starter, professional, business', $data['error']);
    }

    public function testPatchIsForSuperAdminsOnly(): void
    {
        [$alpha] = $this->createThreeOrgs();
        $this->login('admin@localhost.com');

        $this->apiPatch('/api/v1/admin/organizations/' . $alpha->getId(), ['trialEndsAt' => null]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testEmailLogFiltersByOrganization(): void
    {
        [$alpha] = $this->createThreeOrgs();
        $member = $this->em()->getRepository(User::class)->findOneBy(['email' => 'owner-alpha' . self::EMAIL_DOMAIN]);
        $outsider = $this->createMember($this->createOrg('Delta', 'freemium', null, true, null), 'outsider', OrganizationRole::OWNER);

        $company = $this->em()->createQueryBuilder()
            ->select('c')->from(Company::class, 'c')
            ->where('c.organization IS NOT NULL')
            ->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();
        $this->assertNotNull($company);

        $em = $this->em();
        $lifecycle = (new EmailLog())->setToEmail('to-member' . self::EMAIL_DOMAIN)->setSubject('')->setCategory('trial_expiration')
            ->setSentBy($member);
        $other = (new EmailLog())->setToEmail('to-outsider' . self::EMAIL_DOMAIN)->setSubject('')->setCategory('trial_expiration')
            ->setSentBy($outsider);
        $document = (new EmailLog())->setToEmail('to-client' . self::EMAIL_DOMAIN)->setSubject('')->setCategory('invoice')
            ->setCompany($company);
        foreach ([$lifecycle, $other, $document] as $log) {
            $em->persist($log);
        }
        $em->flush();

        $this->login('superadmin@storno.ro');

        $ids = function (string $orgId): array {
            $data = $this->apiGet('/api/v1/admin/email-log?limit=100&recipientEmail=' . urlencode(self::EMAIL_DOMAIN) . '&organizationId=' . $orgId);
            $this->assertResponseIsSuccessful();

            return array_column($data['data'], 'id');
        };

        $this->assertSame([(string) $lifecycle->getId()], $ids((string) $alpha->getId()));
        $this->assertSame([(string) $document->getId()], $ids((string) $company->getOrganization()->getId()));

        $this->apiGet('/api/v1/admin/email-log?organizationId=not-a-uuid');
        $this->assertResponseStatusCodeSame(400);
    }
}
