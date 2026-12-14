<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\ResetPassword;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * A user with passwordLocked set cannot change or reset their own password, nor enrol a passkey
 * or MFA. Everything else keeps working.
 */
class PasswordLockTest extends ApiTestCase
{
    private const SUPER_ADMIN = 'superadmin@storno.ro';
    private const PASSWORD = 'first-Password1';
    private const JSON = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

    /** @var list<string> */
    private array $userIds = [];
    /** @var list<string> */
    private array $emails = [];

    protected function tearDown(): void
    {
        if ($this->userIds !== []) {
            $db = $this->db();
            foreach ($this->userIds as $id) {
                foreach (['users_reset_password', 'login_history', 'user_totp_secret', 'user_backup_code', 'user_passkey', 'organization_membership'] as $table) {
                    $db->executeStatement("DELETE FROM {$table} WHERE user_id = ?", [$id]);
                }
                $db->executeStatement('DELETE FROM audit_log WHERE user_id = ? OR entity_id = ?', [$id, $id]);
                $db->executeStatement('DELETE FROM user WHERE id = ?', [$id]);
            }
            foreach ($this->emails as $email) {
                $db->executeStatement('DELETE FROM refresh_token WHERE username = ?', [$email]);
            }
        }
        parent::tearDown();
    }

    public function testMeShowsTheFlag(): void
    {
        [$email] = $this->createUser(locked: true);
        $this->login($email, self::PASSWORD);
        $data = $this->apiGet('/api/v1/me');
        $this->assertResponseIsSuccessful();
        $this->assertTrue($data['passwordLocked']);

        [$free] = $this->createUser(locked: false);
        $this->login($free, self::PASSWORD);
        $this->assertFalse($this->apiGet('/api/v1/me')['passwordLocked']);
    }

    public function testChangePasswordIsRefusedAndNothingChanges(): void
    {
        [$email] = $this->createUser(locked: true);
        $this->login($email, self::PASSWORD);

        $data = $this->apiPatch('/api/v1/me', [
            'firstName' => 'Renamed',
            'currentPassword' => self::PASSWORD,
            'newPassword' => 'second-Password2',
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame('PASSWORD_LOCKED', $data['code']);

        // The old password still signs in, and the rest of the request was not applied.
        $this->login($email, self::PASSWORD);
        $this->assertNotSame('Renamed', $this->db()->fetchOne('SELECT first_name FROM user WHERE email = ?', [$email]));
    }

    public function testProfileEditWithoutPasswordStillWorks(): void
    {
        [$email] = $this->createUser(locked: true);
        $this->login($email, self::PASSWORD);

        $this->apiPatch('/api/v1/me', ['firstName' => 'Renamed']);
        $this->assertResponseIsSuccessful();
        $this->assertSame('Renamed', $this->db()->fetchOne('SELECT first_name FROM user WHERE email = ?', [$email]));
    }

    public function testFirstPasswordOnASocialOnlyAccountIsRefused(): void
    {
        [$email, $id] = $this->createUser(locked: true);
        $this->db()->executeStatement('UPDATE user SET password = NULL, google_id = ? WHERE id = ?', ['google-' . uniqid(), $id]);
        $this->token = $this->jwtFor($email);

        $data = $this->apiPatch('/api/v1/me', ['newPassword' => 'second-Password2', 'verificationToken' => 'x']);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame('PASSWORD_LOCKED', $data['code']);
        $this->assertNull($this->db()->fetchOne('SELECT password FROM user WHERE id = ?', [$id]) ?: null);
    }

    public function testForgotPasswordSendsNothingAndAnswersLikeAnUnknownEmail(): void
    {
        [$email, $id] = $this->createUser(locked: true);

        $locked = $this->forgot($email);
        $unknown = $this->forgot('nobody-' . uniqid() . '@example.com');

        $this->assertSame($unknown['status'], $locked['status']);
        $this->assertSame($unknown['body'], $locked['body']);
        $this->assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM users_reset_password WHERE user_id = ?', [$id]));
    }

    public function testForgotPasswordStillWorksForAnUnlockedUser(): void
    {
        [$email, $id] = $this->createUser(locked: false);

        $this->forgot($email);
        $this->assertSame(1, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM users_reset_password WHERE user_id = ?', [$id]));
    }

    public function testResetPasswordRefusesAnExistingTokenForALockedUser(): void
    {
        [$email, $id] = $this->createUser(locked: false);
        $em = $this->em();
        $user = $em->find(User::class, $id);
        $reset = (new ResetPassword())
            ->setUser($user)
            ->setToken(bin2hex(random_bytes(16)))
            ->setExpiresAt(new \DateTimeImmutable('+1 hour'));
        $em->persist($reset);
        // The lock is set after the token was issued.
        $user->setPasswordLocked(true);
        $em->flush();

        $this->client->request('POST', '/api/auth/reset-password', [], [], self::JSON, json_encode([
            'token' => $reset->getToken(),
            'password' => 'after-Reset-3',
        ]));
        $this->assertResponseStatusCodeSame(400);
        $this->assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM users_reset_password WHERE user_id = ?', [$id]));
        $this->login($email, self::PASSWORD);
    }

    public function testMfaAndPasskeyEnrolmentAreRefused(): void
    {
        [$email] = $this->createUser(locked: true);
        $this->login($email, self::PASSWORD);

        $routes = [
            ['POST', '/api/v1/me/mfa/totp/setup'],
            ['POST', '/api/v1/me/mfa/totp/enable'],
            ['POST', '/api/v1/me/mfa/totp/disable'],
            ['POST', '/api/v1/me/mfa/backup-codes/regenerate'],
            ['POST', '/api/v1/passkey/register/options'],
            ['POST', '/api/v1/passkey/register'],
            ['DELETE', '/api/v1/me/passkeys/00000000-0000-4000-8000-000000000000'],
        ];
        foreach ($routes as [$method, $uri]) {
            $this->client->request($method, $uri, [], [], $this->buildHeaders(), '{"code":"123456","password":"x"}');
            $this->assertResponseStatusCodeSame(403, $method . ' ' . $uri);
            $body = json_decode($this->client->getResponse()->getContent(), true);
            $this->assertSame('PASSWORD_LOCKED', $body['code'], $uri);
        }
    }

    public function testMfaSetupStillWorksForAnUnlockedUser(): void
    {
        [$email] = $this->createUser(locked: false);
        $this->login($email, self::PASSWORD);

        $this->apiPost('/api/v1/me/mfa/totp/setup');
        $this->assertResponseIsSuccessful();
    }

    public function testAdminSendPasswordResetAnswers409ForALockedUser(): void
    {
        [, $id] = $this->createUser(locked: true);
        $this->login(self::SUPER_ADMIN);

        $data = $this->apiPost('/api/v1/admin/users/' . $id . '/send-password-reset');
        $this->assertResponseStatusCodeSame(409);
        $this->assertSame('PASSWORD_LOCKED', $data['code']);
        $this->assertStringContainsString('locked', $data['error']);
        $this->assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM users_reset_password WHERE user_id = ?', [$id]));
    }

    public function testAdminDetailShowsTheFlag(): void
    {
        [, $id] = $this->createUser(locked: true);
        $this->login(self::SUPER_ADMIN);

        $data = $this->apiGet('/api/v1/admin/users/' . $id);
        $this->assertResponseIsSuccessful();
        $this->assertTrue($data['passwordLocked']);
    }

    /** @return array{status: int, body: string} */
    private function forgot(string $email): array
    {
        $this->token = null;
        $this->client->request('POST', '/api/auth/forgot-password', [], [], self::JSON, json_encode(['email' => $email, 'turnstileToken' => 'test']));

        return ['status' => $this->client->getResponse()->getStatusCode(), 'body' => $this->client->getResponse()->getContent()];
    }

    private function jwtFor(string $email): string
    {
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => $email]);

        return static::getContainer()->get('lexik_jwt_authentication.jwt_manager')->create($user);
    }

    /** @return array{string, string} email and id */
    private function createUser(bool $locked): array
    {
        $em = $this->em();
        $user = (new User())
            ->setEmail('pwlock-' . bin2hex(random_bytes(4)) . '@example.com')
            ->setFirstName('Test')
            ->setLastName('User')
            ->setRoles(['ROLE_USER'])
            ->setEmailVerified(true)
            ->setActive(true)
            ->setPasswordLocked($locked);
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));
        $em->persist($user);
        $em->flush();

        $this->userIds[] = (string) $user->getId();
        $this->emails[] = $user->getEmail();

        return [$user->getEmail(), (string) $user->getId()];
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function db(): Connection
    {
        return $this->em()->getConnection();
    }
}
