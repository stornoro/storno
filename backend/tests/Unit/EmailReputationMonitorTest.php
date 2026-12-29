<?php

namespace App\Tests\Unit;

use App\Entity\Organization;
use App\Repository\EmailLogRepository;
use App\Service\EmailReputationMonitor;
use App\Service\NotificationService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * One organization with a bad recipient list must lose its own sending
 * before the shared sender loses its standing.
 */
class EmailReputationMonitorTest extends TestCase
{
    public function testSmallSamplesNeverPause(): void
    {
        self::assertNull(EmailReputationMonitor::verdict(49, 49, 49));
    }

    public function testBounceRate(): void
    {
        self::assertNull(EmailReputationMonitor::verdict(1000, 79, 0));
        self::assertStringContainsString('80 of 1000', (string) EmailReputationMonitor::verdict(1000, 80, 0));
    }

    public function testComplaintsNeedBothACountAndARate(): void
    {
        self::assertNull(EmailReputationMonitor::verdict(100, 0, 2), 'two reports are not a pattern');
        self::assertNull(EmailReputationMonitor::verdict(5000, 0, 3), 'three reports in five thousand emails are noise');
        self::assertStringContainsString('reported as spam', (string) EmailReputationMonitor::verdict(400, 0, 3));
    }

    public function testEvaluatePausesOnceAndCountsFromTheLastResume(): void
    {
        $org = (new Organization())->setName('Acme SRL');
        $resumedAt = new \DateTimeImmutable('-2 days');
        $org->resumeEmailSending($resumedAt);

        $since = null;
        $repo = $this->createMock(EmailLogRepository::class);
        $repo->expects(self::once())->method('reputationCounts')->willReturnCallback(
            static function (Organization $o, \DateTimeInterface $from) use (&$since) {
                $since = $from;

                return ['sent' => 200, 'bounced' => 30, 'complaints' => 0];
            },
        );
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');
        $em->method('createQuery')->willThrowException(new \RuntimeException('no database in a unit test'));

        $monitor = new EmailReputationMonitor($repo, $em, $this->createMock(NotificationService::class), new NullLogger());

        self::assertTrue($monitor->evaluate($org));
        self::assertTrue($org->isEmailSendingPaused());
        self::assertStringContainsString('30 of 200', (string) $org->getEmailSendingPausedReason());
        self::assertSame($resumedAt->modify('+1 second')->format('c'), $since?->format('c'));

        // Already paused: nothing is counted again
        self::assertFalse($monitor->evaluate($org));
    }

    public function testGoodStandingLeavesTheOrganizationAlone(): void
    {
        $org = new Organization();
        $repo = $this->createMock(EmailLogRepository::class);
        $repo->method('reputationCounts')->willReturn(['sent' => 5000, 'bounced' => 40, 'complaints' => 1]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('flush');

        $monitor = new EmailReputationMonitor($repo, $em, $this->createMock(NotificationService::class), new NullLogger());

        self::assertFalse($monitor->evaluate($org));
        self::assertFalse($org->isEmailSendingPaused());
    }
}
