<?php

namespace App\Tests\Unit;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** app:user:lock-password sets and clears the flag, and app:user:change-password still works on a locked user. */
class LockPasswordCommandTest extends KernelTestCase
{
    private const EMAIL = 'lock-command@lock-test.example.test';

    private Connection $db;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get('doctrine')->getConnection();
        $this->cleanUp();
        $tester = $this->runCommand('app:user:create', ['--email' => self::EMAIL, '--password' => 'test-password']);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        $id = $this->db->fetchOne('SELECT id FROM user WHERE email = ?', [self::EMAIL]);
        if ($id) {
            $orgIds = $this->db->fetchFirstColumn('SELECT organization_id FROM organization_membership WHERE user_id = ?', [$id]);
            $this->db->executeStatement('DELETE FROM organization_membership WHERE user_id = ?', [$id]);
            foreach ($orgIds as $orgId) {
                $this->db->executeStatement('DELETE FROM organization WHERE id = ?', [$orgId]);
            }
            $this->db->executeStatement('DELETE FROM user WHERE id = ?', [$id]);
        }
    }

    private function runCommand(string $command, array $input): CommandTester
    {
        $tester = new CommandTester((new Application(self::$kernel))->find($command));
        $tester->execute($input);

        return $tester;
    }

    private function locked(): bool
    {
        return (bool) $this->db->fetchOne('SELECT password_locked FROM user WHERE email = ?', [self::EMAIL]);
    }

    public function testLockThenUnlock(): void
    {
        self::assertFalse($this->locked());

        $lock = $this->runCommand('app:user:lock-password', ['email' => strtoupper(self::EMAIL)]);
        self::assertSame(Command::SUCCESS, $lock->getStatusCode(), $lock->getDisplay());
        self::assertTrue($this->locked());

        $again = $this->runCommand('app:user:lock-password', ['email' => self::EMAIL]);
        self::assertStringContainsString('already locked', $again->getDisplay());

        $unlock = $this->runCommand('app:user:lock-password', ['email' => self::EMAIL, '--unlock' => true]);
        self::assertSame(Command::SUCCESS, $unlock->getStatusCode(), $unlock->getDisplay());
        self::assertFalse($this->locked());
    }

    public function testChangePasswordCommandStillWorksOnALockedUser(): void
    {
        $this->runCommand('app:user:lock-password', ['email' => self::EMAIL]);
        $before = $this->db->fetchOne('SELECT password FROM user WHERE email = ?', [self::EMAIL]);

        $tester = $this->runCommand('app:user:change-password', ['--email' => self::EMAIL, '--password' => 'rotated-Password9']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertNotSame($before, $this->db->fetchOne('SELECT password FROM user WHERE email = ?', [self::EMAIL]));
        self::assertTrue($this->locked());
    }

    public function testUnknownEmailFails(): void
    {
        $tester = $this->runCommand('app:user:lock-password', ['email' => 'nobody@lock-test.example.test']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('No user with email', $tester->getDisplay());
    }
}
