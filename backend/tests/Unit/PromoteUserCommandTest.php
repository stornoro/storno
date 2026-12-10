<?php

namespace App\Tests\Unit;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** app:user:promote grants and revokes ROLE_SUPER_ADMIN; app:user:create --super-admin grants it at creation. */
class PromoteUserCommandTest extends KernelTestCase
{
    private const EMAIL_DOMAIN = '@promote-test.example.test';

    private Connection $db;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get('doctrine')->getConnection();
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        $this->cleanUp();
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        $userIds = $this->db->fetchFirstColumn('SELECT id FROM user WHERE email LIKE ?', ['%' . self::EMAIL_DOMAIN]);
        if ($userIds) {
            $in = implode(',', array_fill(0, \count($userIds), '?'));
            $orgIds = $this->db->fetchFirstColumn("SELECT organization_id FROM organization_membership WHERE user_id IN ($in)", $userIds);
            $this->db->executeStatement("DELETE FROM organization_membership WHERE user_id IN ($in)", $userIds);
            if ($orgIds) {
                $this->db->executeStatement(
                    'DELETE FROM organization WHERE id IN (' . implode(',', array_fill(0, \count($orgIds), '?')) . ')',
                    $orgIds,
                );
            }
            $this->db->executeStatement("DELETE FROM user WHERE id IN ($in)", $userIds);
        }
    }

    private function runCommand(string $command, array $input): CommandTester
    {
        $tester = new CommandTester((new Application(self::$kernel))->find($command));
        $tester->execute($input);

        return $tester;
    }

    private function createUser(string $localPart, array $options = []): string
    {
        $email = $localPart . self::EMAIL_DOMAIN;
        $tester = $this->runCommand('app:user:create', ['--email' => $email, '--password' => 'test-password'] + $options);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        return $email;
    }

    private function storedRoles(string $email): array
    {
        return json_decode((string) $this->db->fetchOne('SELECT roles FROM user WHERE email = ?', [$email]), true);
    }

    public function testCreateWithSuperAdmin(): void
    {
        $email = $this->createUser('created', ['--super-admin' => true]);

        self::assertContains('ROLE_SUPER_ADMIN', $this->storedRoles($email));
        self::assertNotContains('ROLE_ADMIN', $this->storedRoles($email));
    }

    public function testCreateWithoutSuperAdminGrantsNoAdminRole(): void
    {
        $email = $this->createUser('plain');

        self::assertSame(['ROLE_USER'], $this->storedRoles($email));
    }

    public function testGrantThenRevoke(): void
    {
        $email = $this->createUser('promoted');

        $grant = $this->runCommand('app:user:promote', ['email' => strtoupper($email)]);
        self::assertSame(Command::SUCCESS, $grant->getStatusCode(), $grant->getDisplay());
        self::assertContains('ROLE_SUPER_ADMIN', $this->storedRoles($email));
        self::assertStringContainsString('Roles before: ROLE_USER', $grant->getDisplay());
        self::assertMatchesRegularExpression('/Roles after:\s+ROLE_USER, ROLE_SUPER_ADMIN/', $grant->getDisplay());

        $again = $this->runCommand('app:user:promote', ['email' => $email]);
        self::assertSame(Command::SUCCESS, $again->getStatusCode());
        self::assertStringContainsString('already a super admin', $again->getDisplay());

        // The fixture super admin is still there, so this one is not the last.
        $revoke = $this->runCommand('app:user:promote', ['email' => $email, '--revoke' => true]);
        self::assertSame(Command::SUCCESS, $revoke->getStatusCode(), $revoke->getDisplay());
        self::assertNotContains('ROLE_SUPER_ADMIN', $this->storedRoles($email));
        self::assertMatchesRegularExpression('/Roles before:\s+ROLE_USER, ROLE_SUPER_ADMIN/', $revoke->getDisplay());
    }

    public function testRefusesToRevokeTheLastSuperAdmin(): void
    {
        $email = $this->createUser('last', ['--super-admin' => true]);

        // Make this user the only active super admin for the length of the transaction, which
        // is rolled back, so the shared fixture super admin never changes for other tests.
        $this->db->beginTransaction();
        $this->db->executeStatement(
            "UPDATE user SET active = 0 WHERE roles LIKE '%\"ROLE_SUPER_ADMIN\"%' AND email <> ?",
            [$email],
        );

        $tester = $this->runCommand('app:user:promote', ['email' => $email, '--revoke' => true]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('last active super admin', $tester->getDisplay());
        self::assertContains('ROLE_SUPER_ADMIN', $this->storedRoles($email));

        $this->db->rollBack();
    }

    public function testUnknownEmailFails(): void
    {
        $tester = $this->runCommand('app:user:promote', ['email' => 'nobody' . self::EMAIL_DOMAIN]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('No user with email', $tester->getDisplay());
    }
}
