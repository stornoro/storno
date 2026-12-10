<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\ApiToken;
use App\Entity\User;
use App\Entity\UserBackupCode;
use App\Entity\UserDevice;
use App\Entity\UserPasskey;
use App\Entity\UserTotpSecret;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class AdminUserTest extends ApiTestCase
{
    private const SUPER_ADMIN = 'superadmin@storno.ro';
    private const PASSWORD = 'password';

    /** @var list<string> */
    private array $createdUserIds = [];
    /** @var list<string> */
    private array $createdEmails = [];
    /** @var list<string> */
    private array $createdTokenIds = [];
    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = 'adm-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $db = $this->db();
        $ids = $this->createdUserIds;
        if ($ids !== []) {
            $list = [ArrayParameterType::STRING];
            $db->executeStatement('DELETE FROM audit_log WHERE user_id IN (?) OR entity_id IN (?)', [$ids, $ids], [ArrayParameterType::STRING, ArrayParameterType::STRING]);
            if ($this->createdTokenIds !== []) {
                $db->executeStatement('DELETE FROM audit_log WHERE entity_id IN (?)', [$this->createdTokenIds], $list);
            }
            foreach (['login_history', 'api_token', 'users_reset_password', 'user_passkey', 'user_totp_secret', 'user_backup_code', 'user_device', 'organization_membership'] as $table) {
                $db->executeStatement("DELETE FROM {$table} WHERE user_id IN (?)", [$ids], $list);
            }
            $db->executeStatement('DELETE FROM refresh_token WHERE username IN (?)', [$this->createdEmails], $list);
            $db->executeStatement('DELETE FROM user WHERE id IN (?)', [$ids], $list);
        }

        parent::tearDown();
    }

    // ── Access ──────────────────────────────────────────────────────────

    public function testNormalUserGets403OnEveryNewRoute(): void
    {
        $target = $this->createUser('target');
        $this->login('admin@localhost.com');

        $tokenId = '00000000-0000-7000-8000-000000000000';
        $routes = [
            ['GET', '/api/v1/admin/users/' . $target],
            ['GET', '/api/v1/admin/users/export'],
            ['POST', '/api/v1/admin/users/' . $target . '/reset-2fa'],
            ['POST', '/api/v1/admin/users/' . $target . '/revoke-sessions'],
            ['POST', '/api/v1/admin/users/' . $target . '/api-tokens/' . $tokenId . '/revoke'],
            ['POST', '/api/v1/admin/users/' . $target . '/send-password-reset'],
            ['POST', '/api/v1/admin/impersonation/stop'],
        ];

        foreach ($routes as [$method, $uri]) {
            $this->client->request($method, $uri, [], [], $this->buildHeaders(), '{}');
            $this->assertResponseStatusCodeSame(403, $method . ' ' . $uri);
        }
    }

    // ── Detail ──────────────────────────────────────────────────────────

    public function testDetailShapeAndNoSecrets(): void
    {
        $targetId = $this->createUser('detail');
        // One real sign-in so recentLogins has a row, made before 2FA is on.
        $this->login($this->emailFor('detail'));
        $this->addSecurityFixtures($targetId);
        $this->login(self::SUPER_ADMIN);

        $data = $this->apiGet('/api/v1/admin/users/' . $targetId);
        $this->assertResponseIsSuccessful();

        foreach (['id', 'email', 'roles', 'active', 'emailVerified', 'lastConnectedAt', 'createdAt', 'organizations', 'companies', 'security', 'devices', 'apiTokens', 'oauthClients', 'activeRefreshTokens', 'anafTokens', 'recentLogins', 'recentAuditLogs', 'jwtTtlSeconds'] as $key) {
            $this->assertArrayHasKey($key, $data, $key);
        }

        $this->assertSame($targetId, $data['id']);
        $this->assertTrue($data['security']['twoFactorEnabled']);
        $this->assertSame(2, $data['security']['backupCodesRemaining']);
        $this->assertSame(1, $data['security']['passkeyCount']);
        $this->assertSame('Test key', $data['security']['passkeys'][0]['name']);
        $this->assertContains('password', $data['security']['signInMethods']);
        $this->assertContains('passkey', $data['security']['signInMethods']);

        $this->assertCount(1, $data['devices']);
        $this->assertTrue($data['devices'][0]['hasPushToken']);
        $this->assertArrayNotHasKey('token', $data['devices'][0]);

        $this->assertCount(1, $data['apiTokens']);
        $this->assertArrayNotHasKey('tokenHash', $data['apiTokens'][0]);

        $this->assertGreaterThanOrEqual(1, $data['activeRefreshTokens']);
        $this->assertCount(1, $data['recentLogins']);
        $this->assertArrayHasKey('ipAddress', $data['recentLogins'][0]);
        $this->assertSame(3600, $data['jwtTtlSeconds']);

        $raw = $this->client->getResponse()->getContent();
        $this->assertStringNotContainsString('push-token-secret-value', $raw);
        $this->assertStringNotContainsString('TOTPSECRETVALUE', $raw);
        $this->assertStringNotContainsString(str_repeat('a', 64), $raw);
    }

    public function testDetailOfFixtureUserListsOrganizationsAndCompanies(): void
    {
        $id = (string) $this->db()->fetchOne('SELECT id FROM user WHERE email = ?', ['admin@localhost.com']);
        $this->login(self::SUPER_ADMIN);

        $data = $this->apiGet('/api/v1/admin/users/' . $id);
        $this->assertResponseIsSuccessful();

        $this->assertNotEmpty($data['organizations']);
        foreach (['id', 'name', 'plan', 'role', 'membershipActive', 'subscriptionStatus', 'trialEndsAt'] as $key) {
            $this->assertArrayHasKey($key, $data['organizations'][0]);
        }
        $this->assertNotEmpty($data['companies']);
        foreach (['id', 'name', 'cif', 'organizationId'] as $key) {
            $this->assertArrayHasKey($key, $data['companies'][0]);
        }
    }

    public function testDetailUnknownUserIs404(): void
    {
        $this->login(self::SUPER_ADMIN);
        $this->apiGet('/api/v1/admin/users/00000000-0000-7000-8000-000000000000');
        $this->assertResponseStatusCodeSame(404);
    }

    // ── List and export ─────────────────────────────────────────────────

    public function testListSortsAndFilters(): void
    {
        $this->createUser('b-active', active: true, verified: true);
        $this->createUser('a-inactive', active: false, verified: false);
        $this->createUser('c-super', roles: ['ROLE_SUPER_ADMIN']);
        $this->login(self::SUPER_ADMIN);

        $base = '/api/v1/admin/users?search=' . $this->prefix;

        $asc = $this->apiGet($base . '&sort=email&order=asc');
        $this->assertResponseIsSuccessful();
        $this->assertSame(3, $asc['total']);
        $this->assertSame([$this->emailFor('a-inactive'), $this->emailFor('b-active'), $this->emailFor('c-super')], array_column($asc['data'], 'email'));
        $this->assertArrayHasKey('organizations', $asc['data'][0]);

        $desc = $this->apiGet($base . '&sort=email&order=desc');
        $this->assertSame($this->emailFor('c-super'), $desc['data'][0]['email']);

        $inactive = $this->apiGet($base . '&active=0');
        $this->assertSame([$this->emailFor('a-inactive')], array_column($inactive['data'], 'email'));

        $unverified = $this->apiGet($base . '&verified=0');
        $this->assertSame([$this->emailFor('a-inactive')], array_column($unverified['data'], 'email'));

        $supers = $this->apiGet($base . '&role=super_admin');
        $this->assertSame([$this->emailFor('c-super')], array_column($supers['data'], 'email'));

        $this->apiGet($base . '&sort=password');
        $this->assertResponseStatusCodeSame(400);
        $this->apiGet($base . '&active=yes');
        $this->assertResponseStatusCodeSame(400);
    }

    public function testListRowsCarryOrganizations(): void
    {
        $this->login(self::SUPER_ADMIN);
        $data = $this->apiGet('/api/v1/admin/users?search=admin@localhost.com');
        $this->assertResponseIsSuccessful();

        $row = $data['data'][0];
        $this->assertNotEmpty($row['organizations']);
        $this->assertSame(['id', 'name', 'plan', 'role'], array_keys($row['organizations'][0]));
    }

    public function testCsvExportFollowsFiltersAndNeutralisesFormulas(): void
    {
        $this->createUser('csv-one', firstName: '=HYPERLINK("http://example.test")');
        $this->createUser('csv-two', active: false);
        $this->login(self::SUPER_ADMIN);

        $this->client->request('GET', '/api/v1/admin/users/export?search=' . $this->prefix . '&active=1', [], [], $this->buildHeaders());
        $this->assertResponseStatusCodeSame(200);
        $this->assertStringContainsString('text/csv', $this->client->getResponse()->headers->get('Content-Type'));

        $csv = $this->client->getInternalResponse()->getContent();
        $this->assertStringContainsString('email', $csv);
        $this->assertStringContainsString($this->emailFor('csv-one'), $csv);
        $this->assertStringNotContainsString($this->emailFor('csv-two'), $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
    }

    // ── Security actions ────────────────────────────────────────────────

    public function testResetTwoFactorKeepsPasskeysByDefault(): void
    {
        $targetId = $this->createUser('reset');
        $this->addSecurityFixtures($targetId);
        $this->login(self::SUPER_ADMIN);

        $data = $this->apiPost('/api/v1/admin/users/' . $targetId . '/reset-2fa');
        $this->assertResponseIsSuccessful();
        $this->assertTrue($data['totpRemoved']);
        $this->assertSame(2, $data['backupCodesRemoved']);
        $this->assertSame(0, $data['passkeysRemoved']);
        $this->assertSame(1, $data['passkeysRemaining']);

        $db = $this->db();
        $this->assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM user_totp_secret WHERE user_id = ?', [$targetId]));
        $this->assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM user_backup_code WHERE user_id = ?', [$targetId]));
        $this->assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM user_passkey WHERE user_id = ?', [$targetId]));

        $this->assertAdminAudit('admin.reset_2fa', $targetId);

        $data = $this->apiPost('/api/v1/admin/users/' . $targetId . '/reset-2fa', ['passkeys' => true]);
        $this->assertSame(1, $data['passkeysRemoved']);
        $this->assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM user_passkey WHERE user_id = ?', [$targetId]));
    }

    public function testRevokeSessionsDeletesRefreshTokens(): void
    {
        $targetId = $this->createUser('sessions');
        $this->login($this->emailFor('sessions'));
        $this->login($this->emailFor('sessions'));
        $db = $this->db();
        $this->assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM refresh_token WHERE username = ?', [$this->emailFor('sessions')]));

        $this->login(self::SUPER_ADMIN);
        $data = $this->apiPost('/api/v1/admin/users/' . $targetId . '/revoke-sessions');
        $this->assertResponseIsSuccessful();
        $this->assertSame(2, $data['refreshTokensRevoked']);
        $this->assertSame(3600, $data['jwtTtlSeconds']);
        $this->assertArrayHasKey('issuedJwtsValidUntil', $data);

        $this->assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM refresh_token WHERE username = ?', [$this->emailFor('sessions')]));
        $this->assertAdminAudit('admin.revoke_sessions', $targetId);
    }

    public function testRevokeApiToken(): void
    {
        $targetId = $this->createUser('apikey');
        $tokenId = $this->addApiToken($targetId);
        $this->login(self::SUPER_ADMIN);

        $data = $this->apiPost('/api/v1/admin/users/' . $targetId . '/api-tokens/' . $tokenId . '/revoke');
        $this->assertResponseIsSuccessful();
        $this->assertFalse($data['alreadyRevoked']);
        $this->assertNotNull($this->db()->fetchOne('SELECT revoked_at FROM api_token WHERE id = ?', [$tokenId]));
        $this->assertAdminAudit('admin.revoke_api_token', $targetId);

        $again = $this->apiPost('/api/v1/admin/users/' . $targetId . '/api-tokens/' . $tokenId . '/revoke');
        $this->assertResponseIsSuccessful();
        $this->assertTrue($again['alreadyRevoked']);

        // A token of another user is not reachable through this user.
        $otherId = $this->createUser('apikey-other');
        $this->apiPost('/api/v1/admin/users/' . $otherId . '/api-tokens/' . $tokenId . '/revoke');
        $this->assertResponseStatusCodeSame(404);
    }

    public function testSendPasswordReset(): void
    {
        $targetId = $this->createUser('pwreset');
        $this->login(self::SUPER_ADMIN);

        $data = $this->apiPost('/api/v1/admin/users/' . $targetId . '/send-password-reset');
        $this->assertResponseIsSuccessful();
        $this->assertTrue($data['sent']);
        $this->assertSame(1, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM users_reset_password WHERE user_id = ?', [$targetId]));
        $this->assertAdminAudit('admin.send_password_reset', $targetId);
    }

    public function testActionsRefusedOnAnotherSuperAdminButAllowedOnSelf(): void
    {
        $otherAdmin = $this->createUser('other-super', roles: ['ROLE_SUPER_ADMIN']);
        $this->login(self::SUPER_ADMIN);

        foreach (['reset-2fa', 'revoke-sessions', 'send-password-reset'] as $action) {
            $this->apiPost('/api/v1/admin/users/' . $otherAdmin . '/' . $action);
            $this->assertResponseStatusCodeSame(403, $action);
        }
        $this->assertSame(0, (int) $this->db()->fetchOne("SELECT COUNT(*) FROM audit_log WHERE entity_id = ? AND action LIKE 'admin.%'", [$otherAdmin]));

        // On self: revoking own sessions is allowed (it does not touch the JWT in use).
        $selfId = (string) $this->db()->fetchOne('SELECT id FROM user WHERE email = ?', [self::SUPER_ADMIN]);
        $this->apiPost('/api/v1/admin/users/' . $selfId . '/revoke-sessions');
        $this->assertResponseIsSuccessful();
        $this->db()->executeStatement("DELETE FROM audit_log WHERE entity_id = ? AND action = 'admin.revoke_sessions'", [$selfId]);
    }

    // ── Login history ───────────────────────────────────────────────────

    public function testLoginWritesOneRowAndRefreshWritesNone(): void
    {
        $targetId = $this->createUser('history');
        $db = $this->db();

        $this->client->request('POST', '/api/auth', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_USER_AGENT' => 'AdminUserTest/1.0'], json_encode([
            'email' => $this->emailFor('history'),
            'password' => self::PASSWORD,
        ]));
        $this->assertResponseIsSuccessful();
        $login = json_decode($this->client->getResponse()->getContent(), true);

        $rows = $db->fetchAllAssociative('SELECT * FROM login_history WHERE user_id = ?', [$targetId]);
        $this->assertCount(1, $rows);
        $this->assertSame('AdminUserTest/1.0', $rows[0]['device']);
        $this->assertNotSame('00:00:00', substr((string) $rows[0]['date'], 11), 'the time of day is kept');
        $this->assertNotNull($db->fetchOne('SELECT last_connected_at FROM user WHERE id = ?', [$targetId]));

        $this->client->request('POST', '/api/auth/refresh', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'refresh_token' => $login['refresh_token'],
        ]));
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM login_history WHERE user_id = ?', [$targetId]));

        // The user's own list still works and shows only their rows.
        $this->token = $login['token'];
        $own = $this->apiGet('/api/v1/login_histories');
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $own['data']);
        $this->assertSame('AdminUserTest/1.0', $own['data'][0]['attributes']['device']);
    }

    public function testLoginHistoryIsTrimmedPerUser(): void
    {
        $targetId = $this->createUser('trim');
        $db = $this->db();
        for ($i = 0; $i < 52; ++$i) {
            $db->insert('login_history', [
                'id' => (string) \Symfony\Component\Uid\Uuid::v7(),
                'user_id' => $targetId,
                'date' => (new \DateTimeImmutable(sprintf('-%d hours', 100 - $i)))->format('Y-m-d H:i:s'),
                'device' => 'old',
                'ip_address' => '192.0.2.1',
            ]);
        }

        $this->login($this->emailFor('trim'));

        $this->assertSame(50, (int) $db->fetchOne('SELECT COUNT(*) FROM login_history WHERE user_id = ?', [$targetId]));
        $this->assertSame(1, (int) $db->fetchOne("SELECT COUNT(*) FROM login_history WHERE user_id = ? AND device <> 'old'", [$targetId]));
    }

    // ── Impersonation trail ─────────────────────────────────────────────

    public function testChangesMadeWhileImpersonatingCarryTheAdmin(): void
    {
        $targetId = $this->createUser('impersonated');
        $adminId = (string) $this->db()->fetchOne('SELECT id FROM user WHERE email = ?', [self::SUPER_ADMIN]);
        $this->login(self::SUPER_ADMIN);
        $adminToken = $this->token;

        $imp = $this->apiPost('/api/v1/admin/users/' . $targetId . '/impersonate');
        $this->assertResponseIsSuccessful();
        $this->token = $imp['token'];

        $this->apiPatch('/api/v1/me', ['firstName' => 'Changed']);
        $this->assertResponseIsSuccessful();

        $row = $this->db()->fetchAssociative(
            "SELECT * FROM audit_log WHERE entity_type = 'User' AND entity_id = ? AND action = 'update' ORDER BY created_at DESC LIMIT 1",
            [$targetId],
        );
        $this->assertNotFalse($row);
        $changes = json_decode($row['changes'], true);
        $this->assertSame($adminId, $changes['_impersonatedBy']);
        $this->assertSame($targetId, $row['user_id']);

        $stop = $this->apiPost('/api/v1/admin/impersonation/stop');
        $this->assertResponseIsSuccessful();
        $this->assertTrue($stop['stopped']);
        $stopRow = $this->db()->fetchAssociative(
            "SELECT * FROM audit_log WHERE action = 'impersonate_stop' AND entity_id = ? ORDER BY created_at DESC LIMIT 1",
            [$targetId],
        );
        $this->assertNotFalse($stopRow);
        $this->assertSame($adminId, $stopRow['user_id']);

        // A normal admin token (no impersonator claim) cannot stop anything.
        $this->token = $adminToken;
        $this->apiPost('/api/v1/admin/impersonation/stop');
        $this->assertResponseStatusCodeSame(403);

        // Changes without impersonation carry no marker.
        $this->login($this->emailFor('impersonated'));
        $this->apiPatch('/api/v1/me', ['firstName' => 'Again']);
        $row = $this->db()->fetchAssociative(
            "SELECT * FROM audit_log WHERE entity_type = 'User' AND entity_id = ? AND action = 'update' ORDER BY created_at DESC, id DESC LIMIT 1",
            [$targetId],
        );
        $this->assertArrayNotHasKey('_impersonatedBy', json_decode($row['changes'], true));

        $this->db()->executeStatement("DELETE FROM audit_log WHERE action IN ('impersonate', 'impersonate_stop') AND entity_id = ?", [$targetId]);
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    private function db(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function emailFor(string $name): string
    {
        return $this->prefix . '-' . $name . '@example.test';
    }

    private function createUser(string $name, bool $active = true, bool $verified = true, array $roles = ['ROLE_USER'], ?string $firstName = null): string
    {
        $em = $this->em();
        $user = (new User())
            ->setEmail($this->emailFor($name))
            ->setFirstName($firstName ?? 'Test')
            ->setLastName('User')
            ->setRoles($roles)
            ->setEmailVerified($verified)
            ->setActive($active);
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));
        $em->persist($user);
        $em->flush();

        $id = (string) $user->getId();
        $this->createdUserIds[] = $id;
        $this->createdEmails[] = $user->getEmail();

        return $id;
    }

    private function addSecurityFixtures(string $userId): void
    {
        $em = $this->em();
        $user = $em->find(User::class, $userId);

        $totp = (new UserTotpSecret())->setUser($user)->setSecret('TOTPSECRETVALUE')->setVerified(true);
        $user->setTotpSecret($totp);
        $em->persist($totp);

        foreach ([1, 2] as $_) {
            $em->persist((new UserBackupCode())->setUser($user)->setCodeHash(password_hash('code', PASSWORD_BCRYPT, ['cost' => 4])));
        }

        $passkey = (new UserPasskey())->setUser($user)->setName('Test key')->setCredentialId('cred-' . $this->prefix)->setPublicKeyCredentialSource('{}');
        $user->addPasskey($passkey);
        $em->persist($passkey);

        $device = (new UserDevice())->setUser($user)->setPlatform('ios')->setToken('push-token-secret-value');
        $em->persist($device);

        $em->flush();

        $this->addApiToken($userId);
    }

    private function addApiToken(string $userId): string
    {
        $em = $this->em();
        $token = (new ApiToken())
            ->setUser($em->find(User::class, $userId))
            ->setName('Test key')
            ->setTokenHash(str_repeat('a', 64))
            ->setTokenPrefix('af_test')
            ->setScopes(['invoice.view']);
        $em->persist($token);
        $em->flush();

        $id = (string) $token->getId();
        $this->createdTokenIds[] = $id;

        return $id;
    }

    private function assertAdminAudit(string $action, string $targetId): void
    {
        $row = $this->db()->fetchAssociative(
            'SELECT a.*, u.email AS admin_email FROM audit_log a JOIN user u ON u.id = a.user_id WHERE a.action = ? AND a.entity_id = ? ORDER BY a.created_at DESC LIMIT 1',
            [$action, $targetId],
        );
        $this->assertNotFalse($row, $action . ' audit row');
        $this->assertSame('User', $row['entity_type']);
        $this->assertSame(self::SUPER_ADMIN, $row['admin_email']);
        $this->assertNotEmpty($row['ip_address']);

        $changes = json_decode($row['changes'], true);
        $this->assertSame(self::SUPER_ADMIN, $changes['adminEmail']);
        $this->assertArrayHasKey('targetEmail', $changes);
    }
}
