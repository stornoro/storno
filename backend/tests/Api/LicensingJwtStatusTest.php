<?php

declare(strict_types=1);

namespace App\Tests\Api;

use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * A JWT licence carries the id of the licence key it was issued from (claim `jti`), and
 * POST /api/v1/licensing/jwt-status tells a self-hosted instance whether that key is still
 * active. The signing key is generated per test and handed to the SaaS through
 * LICENSING_JWT_PRIVATE_KEY_PATH, the same way production reads it.
 */
class LicensingJwtStatusTest extends ApiTestCase
{
    private const OWNER = 'user@localhost.com';
    private const ENV = 'LICENSING_JWT_PRIVATE_KEY_PATH';

    private string $keyFile;
    private ?string $keyId = null;

    protected function setUp(): void
    {
        $this->keyFile = tempnam(sys_get_temp_dir(), 'lic-jwt-test-');
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        file_put_contents($this->keyFile, $pem);
        $this->setEnv($this->keyFile);

        parent::setUp();
    }

    protected function tearDown(): void
    {
        if ($this->keyId !== null) {
            $this->db()->executeStatement('DELETE FROM license_key WHERE id = ?', [Uuid::fromString($this->keyId)->toRfc4122()]);
        }
        $this->setEnv(null);
        @unlink($this->keyFile);

        parent::tearDown();
    }

    public function testIssuedJwtCarriesTheKeyIdAndStopsBeingActiveOnceTheKeyIsRevoked(): void
    {
        $this->keyId = $this->insertKey();
        $this->login(self::OWNER);

        $issued = $this->apiPost('/api/v1/licensing/keys/' . $this->keyId . '/jwt');
        $this->assertResponseIsSuccessful();
        $claims = $this->claimsOf($issued['jwt']);
        $this->assertSame($this->keyId, $claims['jti']);
        $this->assertEqualsWithDelta(time() + 365 * 86400, $claims['exp'], 60, 'the token still lasts a year');

        $this->assertSame(['active' => true], $this->keyStatus($issued['jwt']));

        $this->apiDelete('/api/v1/licensing/keys/' . $this->keyId);
        $this->assertResponseIsSuccessful();

        $this->assertSame(['active' => false], $this->keyStatus($issued['jwt']));
    }

    public function testATokenWithAForgedKeyIdIsNotActive(): void
    {
        $this->keyId = $this->insertKey();
        $this->login(self::OWNER);
        $jwt = $this->apiPost('/api/v1/licensing/keys/' . $this->keyId . '/jwt')['jwt'];

        [$header, $payload, $signature] = explode('.', $jwt);
        $claims = $this->claimsOf($jwt);
        $claims['jti'] = Uuid::v7()->toRfc4122();
        $forged = $header . '.' . rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=') . '.' . $signature;

        $this->assertSame(['active' => false], $this->keyStatus($forged), 'a payload that does not match the signature is not active');
    }

    public function testAnUnknownKeyIdGetsTheSameAnswerAsARevokedOne(): void
    {
        $this->keyId = $this->insertKey();
        $this->login(self::OWNER);
        $jwt = $this->apiPost('/api/v1/licensing/keys/' . $this->keyId . '/jwt')['jwt'];

        $this->db()->executeStatement('DELETE FROM license_key WHERE id = ?', [Uuid::fromString($this->keyId)->toRfc4122()]);

        $this->assertSame(['active' => false], $this->keyStatus($jwt));
    }

    public function testTheTokenIsRequired(): void
    {
        $this->token = null;
        $this->apiPost('/api/v1/licensing/jwt-status', []);

        $this->assertResponseStatusCodeSame(400);
    }

    /** @return array<string, mixed> */
    private function keyStatus(string $jwt): array
    {
        // The endpoint is public, the JWT in the body is the credential.
        $session = $this->token;
        $this->token = null;
        $answer = $this->apiPost('/api/v1/licensing/jwt-status', ['token' => $jwt]);
        $this->token = $session;
        $this->assertResponseStatusCodeSame(200);

        return $answer;
    }

    /** @return array<string, mixed> */
    private function claimsOf(string $jwt): array
    {
        $payload = explode('.', $jwt)[1];

        return json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
    }

    private function insertKey(): string
    {
        $orgId = $this->db()->fetchOne(
            "SELECT m.organization_id FROM organization_membership m JOIN `user` u ON u.id = m.user_id WHERE u.email = ? AND m.role = 'owner' LIMIT 1",
            [self::OWNER],
        );
        $this->assertNotFalse($orgId, 'the fixture owner has an organization');

        $id = Uuid::v7();
        $this->db()->executeStatement(
            'INSERT INTO license_key (id, organization_id, license_key, active, created_at) VALUES (?, ?, ?, 1, ?)',
            [$id->toRfc4122(), $orgId, bin2hex(random_bytes(32)), (new \DateTimeImmutable())->format('Y-m-d H:i:s')],
        );

        return $id->toRfc4122();
    }

    private function setEnv(?string $value): void
    {
        if ($value === null) {
            unset($_SERVER[self::ENV], $_ENV[self::ENV]);
            putenv(self::ENV);

            return;
        }
        $_SERVER[self::ENV] = $_ENV[self::ENV] = $value;
        putenv(self::ENV . '=' . $value);
    }

    private function db(): Connection
    {
        return static::getContainer()->get('doctrine')->getConnection();
    }
}
