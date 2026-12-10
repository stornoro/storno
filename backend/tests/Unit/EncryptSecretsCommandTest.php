<?php

namespace App\Tests\Unit;

use App\Command\Security\EncryptSecretsCommand;
use App\Security\ColumnSecret;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class EncryptSecretsCommandTest extends TestCase
{
    private const KEY = 'unit-test-key-0123456789abcdef0123456789abcdef';

    protected function tearDown(): void
    {
        ColumnSecret::configure(null);
    }

    public function testOnStartWithoutAKeyLeavesEverythingAndSucceeds(): void
    {
        ColumnSecret::configure(null);
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('iterateAssociative');
        $connection->expects($this->never())->method('update');

        $tester = new CommandTester(new EncryptSecretsCommand($connection, null));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--on-start' => true]));
        $this->assertStringContainsString('STORAGE_ENCRYPTION_KEY is not set', $tester->getDisplay());
    }

    public function testWithoutOnStartAMissingKeyIsStillAnError(): void
    {
        ColumnSecret::configure(null);
        $tester = new CommandTester(new EncryptSecretsCommand($this->createMock(Connection::class), null));

        $this->assertSame(Command::FAILURE, $tester->execute([]));
    }

    public function testOnStartDoesNotEncryptWithATemplatePlaceholderKey(): void
    {
        $placeholder = 'CHANGE_ME_RUN_openssl_rand_hex_32';
        ColumnSecret::configure($placeholder);
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('iterateAssociative');
        $connection->expects($this->never())->method('update');

        $tester = new CommandTester(new EncryptSecretsCommand($connection, $placeholder));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--on-start' => true]));
        $this->assertStringContainsString('template placeholder', $tester->getDisplay());
        $this->assertTrue(EncryptSecretsCommand::isPlaceholderKey('change_me'));
        $this->assertFalse(EncryptSecretsCommand::isPlaceholderKey(self::KEY));
        $this->assertFalse(EncryptSecretsCommand::isPlaceholderKey(null));
    }

    public function testOnStartSucceedsWhenTheDatabaseIsNotReady(): void
    {
        ColumnSecret::configure(self::KEY);
        $connection = $this->createMock(Connection::class);
        $connection->method('iterateAssociative')->willThrowException(new DbalException('Table anaf_token does not exist'));
        $connection->expects($this->never())->method('update');

        $tester = new CommandTester(new EncryptSecretsCommand($connection, self::KEY));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--on-start' => true]));
        $this->assertStringContainsString('database is not ready', $tester->getDisplay());
    }

    public function testOnStartEncryptsPlainRowsAndOnlyWhereTheValueIsUnchanged(): void
    {
        ColumnSecret::configure(self::KEY);
        $sealedRefresh = ColumnSecret::seal('refresh-already-sealed', 'anaf_token.refresh_token');

        $connection = $this->createMock(Connection::class);
        $connection->method('iterateAssociative')->willReturnCallback(static fn (string $sql) => new \ArrayIterator(
            str_contains($sql, 'anaf_token')
                ? [
                    ['id' => 1, 'token' => 'plain-access', 'refresh_token' => 'plain-refresh'],
                    ['id' => 2, 'token' => 'plain-access-2', 'refresh_token' => $sealedRefresh],
                    ['id' => 3, 'token' => ColumnSecret::seal('done', 'anaf_token.token'), 'refresh_token' => null],
                ]
                : [['id' => 7, 'secret' => 'JBSWY3DPEHPK3PXP']],
        ));

        $updates = [];
        $connection->method('update')->willReturnCallback(static function (string $table, array $data, array $criteria) use (&$updates): int {
            $updates[] = [$table, $data, $criteria];

            return 1;
        });

        $tester = new CommandTester(new EncryptSecretsCommand($connection, self::KEY));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--on-start' => true]));
        $this->assertStringContainsString('3 rows changed, 1 skipped, 0 values failed', $tester->getDisplay());
        $this->assertCount(3, $updates);

        [$table, $data, $criteria] = $updates[0];
        $this->assertSame('anaf_token', $table);
        $this->assertSame('plain-access', ColumnSecret::open($data['token'], 'anaf_token.token'));
        $this->assertSame('plain-refresh', ColumnSecret::open($data['refresh_token'], 'anaf_token.refresh_token'));
        $this->assertSame(['id' => 1, 'token' => 'plain-access', 'refresh_token' => 'plain-refresh'], $criteria);

        // The refresh token that was already sealed is neither rewritten nor part of the condition.
        $this->assertSame(['token'], array_keys($updates[1][1]));
        $this->assertSame(['id' => 2, 'token' => 'plain-access-2'], $updates[1][2]);

        $this->assertSame('user_totp_secret', $updates[2][0]);
        $this->assertSame('JBSWY3DPEHPK3PXP', ColumnSecret::open($updates[2][1]['secret'], 'user_totp_secret.secret'));
    }

    public function testOnStartRefusesToDecrypt(): void
    {
        ColumnSecret::configure(self::KEY);
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('update');

        $tester = new CommandTester(new EncryptSecretsCommand($connection, self::KEY));

        $this->assertSame(Command::INVALID, $tester->execute(['--on-start' => true, '--decrypt' => true]));
    }
}
