<?php

namespace App\Tests\Unit;

use App\Entity\AnafToken;
use App\Entity\UserTotpSecret;
use App\Security\ColumnSecret;
use PHPUnit\Framework\TestCase;

class ColumnSecretTest extends TestCase
{
    protected function tearDown(): void
    {
        ColumnSecret::configure(null);
    }

    public function testSealedValueOpensWithTheSameKeyAndContext(): void
    {
        ColumnSecret::configure('key-one');
        $sealed = ColumnSecret::seal('anaf-access-token', 'anaf_token.token');

        $this->assertStringStartsWith('enc:v1:', $sealed);
        $this->assertStringNotContainsString('anaf-access-token', $sealed);
        $this->assertSame('anaf-access-token', ColumnSecret::open($sealed, 'anaf_token.token'));
        $this->assertNotSame($sealed, ColumnSecret::seal('anaf-access-token', 'anaf_token.token'), 'every seal uses a fresh nonce');
    }

    public function testPlainRowWrittenBeforeEncryptionStaysReadable(): void
    {
        ColumnSecret::configure('key-one');

        $this->assertSame('legacy-plain-token', ColumnSecret::open('legacy-plain-token', 'anaf_token.token'));
        $this->assertNull(ColumnSecret::open(null, 'anaf_token.token'));
    }

    public function testWithoutAKeyValuesStayPlain(): void
    {
        ColumnSecret::configure('');

        $this->assertFalse(ColumnSecret::isEnabled());
        $this->assertSame('token', ColumnSecret::seal('token', 'anaf_token.token'));
    }

    public function testCiphertextMovedToAnotherColumnDoesNotOpen(): void
    {
        ColumnSecret::configure('key-one');
        $sealed = ColumnSecret::seal('value', 'anaf_token.token');

        $this->expectException(\RuntimeException::class);
        ColumnSecret::open($sealed, 'anaf_token.refresh_token');
    }

    public function testWrongKeyDoesNotOpen(): void
    {
        ColumnSecret::configure('key-one');
        $sealed = ColumnSecret::seal('value', 'anaf_token.token');
        ColumnSecret::configure('key-two');

        $this->expectException(\RuntimeException::class);
        ColumnSecret::open($sealed, 'anaf_token.token');
    }

    public function testSealingTwiceDoesNotWrapTwice(): void
    {
        ColumnSecret::configure('key-one');
        $sealed = ColumnSecret::seal('value', 'anaf_token.token');

        $this->assertSame($sealed, ColumnSecret::seal($sealed, 'anaf_token.token'));
    }

    public function testAnafTokenStoresCiphertextAndReturnsThePlainToken(): void
    {
        ColumnSecret::configure('key-one');
        $token = (new AnafToken())->setToken('access')->setRefreshToken('refresh');

        $this->assertSame('access', $token->getToken());
        $this->assertSame('refresh', $token->getRefreshToken());
        $this->assertStringStartsWith('enc:v1:', $this->rawProperty($token, 'token'));
        $this->assertStringStartsWith('enc:v1:', $this->rawProperty($token, 'refreshToken'));
    }

    public function testAnafTokenThatCannotBeOpenedReadsAsMissing(): void
    {
        ColumnSecret::configure('key-one');
        $token = (new AnafToken())->setToken('access');
        ColumnSecret::configure('key-two');

        $previous = ini_set('error_log', '/dev/null');
        try {
            $this->assertNull($token->getToken());
        } finally {
            ini_set('error_log', (string) $previous);
        }
    }

    public function testTotpSecretRoundTripsAndFitsTheColumn(): void
    {
        ColumnSecret::configure('key-one');
        // 64 random bytes in base32, the size the TOTP library generates.
        $secret = str_repeat('JBSWY3DP', 13);
        $entity = (new UserTotpSecret())->setSecret($secret);

        $this->assertSame($secret, $entity->getSecret());
        $raw = $this->rawProperty($entity, 'secret');
        $this->assertStringStartsWith('enc:v1:', $raw);
        $this->assertLessThanOrEqual(255, \strlen($raw));
    }

    private function rawProperty(object $entity, string $name): string
    {
        return (string) (new \ReflectionProperty($entity, $name))->getValue($entity);
    }
}
