<?php

namespace App\Tests\Api;

use App\Entity\ResetPassword;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A password change or reset ends the sessions opened before it: the JWT is refused at once and the
 * refresh token is gone. The session that made the change gets a new pair and keeps working.
 */
class SessionRevocationTest extends ApiTestCase
{
    private const JSON = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

    protected function tearDown(): void
    {
        unset($_ENV['REGISTRATION_ENABLED'], $_SERVER['REGISTRATION_ENABLED']);
        parent::tearDown();
    }

    public function testRegisterRefusesAShortPassword(): void
    {
        $_ENV['REGISTRATION_ENABLED'] = $_SERVER['REGISTRATION_ENABLED'] = '1';
        $this->client->request('POST', '/api/auth/register', [], [], self::JSON, json_encode([
            'email' => 'short-' . uniqid() . '@example.com',
            'password' => '1234567',
        ]));

        $this->assertResponseStatusCodeSame(400);
    }

    public function testPasswordChangeEndsOtherSessionsAndKeepsTheCallerSignedIn(): void
    {
        $email = $this->createUser('first-Password1');
        [$otherJwt, $otherRefresh] = $this->signIn($email, 'first-Password1');
        [$callerJwt] = $this->signIn($email, 'first-Password1');

        $this->assertSame(200, $this->statusOf('GET', '/api/v1/me', $otherJwt));

        $this->client->request('PATCH', '/api/v1/me', [], [], self::JSON + ['HTTP_AUTHORIZATION' => 'Bearer ' . $callerJwt], json_encode([
            'currentPassword' => 'first-Password1',
            'newPassword' => 'second-Password2',
        ]));
        $this->assertResponseIsSuccessful();
        $reissued = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertNotEmpty($reissued['token'] ?? null);
        $this->assertNotEmpty($reissued['refresh_token'] ?? null);

        $this->assertSame(401, $this->statusOf('GET', '/api/v1/me', $otherJwt), 'a JWT issued before the change is refused');
        $this->assertSame(401, $this->statusOf('GET', '/api/v1/me', $callerJwt), 'the JWT that made the change is replaced, not kept');
        $this->assertSame(200, $this->statusOf('GET', '/api/v1/me', $reissued['token']));

        $this->client->request('POST', '/api/auth/refresh', [], [], self::JSON, json_encode(['refresh_token' => $otherRefresh]));
        $this->assertResponseStatusCodeSame(401);

        $this->client->request('POST', '/api/auth/refresh', [], [], self::JSON, json_encode(['refresh_token' => $reissued['refresh_token']]));
        $this->assertResponseIsSuccessful();
    }

    public function testShortNewPasswordIsRefusedAndNothingIsRevoked(): void
    {
        $email = $this->createUser('first-Password1');
        [$jwt] = $this->signIn($email, 'first-Password1');

        $this->client->request('PATCH', '/api/v1/me', [], [], self::JSON + ['HTTP_AUTHORIZATION' => 'Bearer ' . $jwt], json_encode([
            'currentPassword' => 'first-Password1',
            'newPassword' => 'short',
        ]));
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame(200, $this->statusOf('GET', '/api/v1/me', $jwt));
    }

    public function testProfileEditWithoutPasswordLeavesSessionsAlone(): void
    {
        $email = $this->createUser('first-Password1');
        [$jwt, $refresh] = $this->signIn($email, 'first-Password1');

        $this->client->request('PATCH', '/api/v1/me', [], [], self::JSON + ['HTTP_AUTHORIZATION' => 'Bearer ' . $jwt], json_encode(['firstName' => 'Ana']));
        $this->assertResponseIsSuccessful();
        $this->assertArrayNotHasKey('token', json_decode($this->client->getResponse()->getContent(), true));

        $this->assertSame(200, $this->statusOf('GET', '/api/v1/me', $jwt));
        $this->client->request('POST', '/api/auth/refresh', [], [], self::JSON, json_encode(['refresh_token' => $refresh]));
        $this->assertResponseIsSuccessful();
    }

    public function testPasswordResetEndsEverySession(): void
    {
        $email = $this->createUser('first-Password1');
        [$jwt, $refresh] = $this->signIn($email, 'first-Password1');

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['email' => $email]);
        $reset = (new ResetPassword())
            ->setUser($user)
            ->setToken(bin2hex(random_bytes(16)))
            ->setExpiresAt(new \DateTimeImmutable('+1 hour'));
        $em->persist($reset);
        $em->flush();

        $this->client->request('POST', '/api/auth/reset-password', [], [], self::JSON, json_encode([
            'token' => $reset->getToken(),
            'password' => 'after-Reset-3',
        ]));
        $this->assertResponseIsSuccessful();

        $this->assertSame(401, $this->statusOf('GET', '/api/v1/me', $jwt));
        $this->client->request('POST', '/api/auth/refresh', [], [], self::JSON, json_encode(['refresh_token' => $refresh]));
        $this->assertResponseStatusCodeSame(401);

        $this->signIn($email, 'after-Reset-3');
    }

    private function createUser(string $password): string
    {
        $_ENV['REGISTRATION_ENABLED'] = $_SERVER['REGISTRATION_ENABLED'] = '1';
        $email = 'session-' . uniqid() . '@example.com';
        $this->client->request('POST', '/api/auth/register', [], [], self::JSON, json_encode([
            'firstName' => 'Session',
            'lastName' => 'Test',
            'email' => $email,
            'password' => $password,
        ]));
        $this->assertResponseStatusCodeSame(201);

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->getRepository(User::class)->findOneBy(['email' => $email])->setEmailVerified(true);
        $em->flush();

        return $email;
    }

    /** @return array{string, string} JWT and refresh token */
    private function signIn(string $email, string $password): array
    {
        $this->client->request('POST', '/api/auth', [], [], self::JSON, json_encode(['email' => $email, 'password' => $password]));
        $this->assertResponseIsSuccessful();
        $data = json_decode($this->client->getResponse()->getContent(), true);

        return [$data['token'], $data['refresh_token']];
    }

    private function statusOf(string $method, string $uri, string $jwt): int
    {
        $this->client->request($method, $uri, [], [], self::JSON + ['HTTP_AUTHORIZATION' => 'Bearer ' . $jwt]);

        return $this->client->getResponse()->getStatusCode();
    }
}
