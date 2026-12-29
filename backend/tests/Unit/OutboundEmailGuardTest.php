<?php

namespace App\Tests\Unit;

use App\Entity\Company;
use App\Entity\Organization;
use App\Entity\User;
use App\Exception\EmailSendBlockedException;
use App\Repository\ClientRepository;
use App\Repository\EmailLogRepository;
use App\Repository\EmailSuppressionRepository;
use App\Service\LicenseManager;
use App\Service\MailerConfigResolver;
use App\Service\OutboundEmailGuard;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The guard sits in front of every user-composed document email. It must
 * stop the Aug 2026 abuse pattern (phishing wording, thousands of recipients
 * from one freemium account) without touching ordinary invoice emails.
 */
class OutboundEmailGuardTest extends TestCase
{
    private function makeGuard(
        string $plan = LicenseManager::PLAN_FREEMIUM,
        bool $canSend = true,
        bool $ownSmtp = false,
        bool $burstAccepted = true,
        int $sentLast24h = 0,
        array $clientEmails = ['client@example.com', 'a@x.ro', 'b@x.ro', 'c@x.ro', 'd@x.ro', 'e@x.ro'],
        array $suppressed = [],
    ): OutboundEmailGuard {
        $license = $this->createMock(LicenseManager::class);
        $license->method('canSendEmails')->willReturn($canSend);
        $license->method('getEffectivePlan')->willReturn($plan);

        $resolver = $this->createMock(MailerConfigResolver::class);
        $resolver->method('resolve')->willReturn($ownSmtp ? ['host' => 'smtp.example.com'] : null);

        $repo = $this->createMock(EmailLogRepository::class);
        $repo->method('countByOrganizationSince')->willReturn($sentLast24h);

        $clients = $this->createMock(ClientRepository::class);
        $clients->method('findMatchingClientEmails')->willReturnCallback(
            static fn (Company $c, array $emails) => array_values(array_intersect(array_map('mb_strtolower', $emails), $clientEmails)),
        );

        $suppressions = $this->createMock(EmailSuppressionRepository::class);
        $suppressions->method('findSuppressed')->willReturnCallback(
            static fn (array $emails) => array_values(array_intersect(array_map('mb_strtolower', $emails), $suppressed)),
        );

        $limit = new RateLimit(
            $burstAccepted ? 5 : 0,
            new \DateTimeImmutable('+300 seconds'),
            $burstAccepted,
            10,
        );
        $limiter = $this->createMock(LimiterInterface::class);
        $limiter->method('consume')->willReturn($limit);
        $factory = $this->createMock(RateLimiterFactoryInterface::class);
        $factory->method('create')->willReturn($limiter);

        return new OutboundEmailGuard($license, $resolver, $repo, $clients, $suppressions, $factory, $factory, new NullLogger());
    }

    private function send(OutboundEmailGuard $guard, string $subject = 'Factura FCT0001 - Acme SRL', string $body = "Buna ziua,\n\nVa trimitem atasat factura FCT0001.", ?array $cc = null, ?array $bcc = null, string $to = 'client@example.com', ?Organization $org = null, bool $queued = false): void
    {
        $company = (new Company())->setOrganization($org ?? new Organization());
        $guard->assertCanSend($company, (new User())->setEmail('me@storno.ro'), 'invoice', $to, $cc, $bcc, $subject, $body, $queued);
    }

    public function testOrdinaryInvoiceEmailPasses(): void
    {
        $this->send($this->makeGuard());
        $this->addToAssertionCount(1);
    }

    public function testPhishingSubjectIsBlocked(): void
    {
        $this->expectException(EmailSendBlockedException::class);
        $this->expectExceptionMessageMatches('/abuse filter/');
        $this->send($this->makeGuard(), 'Confirm Your wallet ownership');
    }

    public function testGermanBankPhishingIsBlocked(): void
    {
        try {
            $this->send($this->makeGuard(), 'Ihre Kontosicherheit erfordert Maßnahmen');
            self::fail('expected block');
        } catch (EmailSendBlockedException $e) {
            self::assertSame(EmailSendBlockedException::CODE_CONTENT_BLOCKED, $e->errorCode);
            self::assertSame(422, $e->httpStatus);
        }
    }

    public function testActiveHtmlInBodyIsBlockedEvenWithOwnSmtp(): void
    {
        $this->expectException(EmailSendBlockedException::class);
        $this->send($this->makeGuard(ownSmtp: true), 'Factura', '<form action="https://evil.example"><input name="pw"></form>');
    }

    public function testOwnSmtpSkipsWordingAndVolumeChecks(): void
    {
        $this->send($this->makeGuard(ownSmtp: true, burstAccepted: false, sentLast24h: 40000), 'Wallet reminder');
        $this->addToAssertionCount(1);
    }

    public function testOwnSmtpKeepsAHighDailyCap(): void
    {
        try {
            $this->send($this->makeGuard(ownSmtp: true, sentLast24h: OutboundEmailGuard::OWN_SENDER_DAILY_LIMIT));
            self::fail('expected block');
        } catch (EmailSendBlockedException $e) {
            self::assertSame(EmailSendBlockedException::CODE_DAILY_LIMIT, $e->errorCode);
            self::assertStringNotContainsString('own domain', $e->getMessage());
        }
    }

    public function testSuppressedRecipientIsBlockedOnEverySender(): void
    {
        foreach ([false, true] as $ownSmtp) {
            try {
                $this->send($this->makeGuard(ownSmtp: $ownSmtp, suppressed: ['client@example.com']), to: 'Client@Example.com');
                self::fail('expected block');
            } catch (EmailSendBlockedException $e) {
                self::assertSame(EmailSendBlockedException::CODE_RECIPIENT_SUPPRESSED, $e->errorCode);
                self::assertSame(422, $e->httpStatus);
                self::assertFalse($e->isOrganizationWide());
            }
        }
    }

    public function testSuppressedCopyRecipientIsBlocked(): void
    {
        $this->expectException(EmailSendBlockedException::class);
        $this->expectExceptionMessageMatches('/a@x\.ro rejected an earlier email/');
        $this->send($this->makeGuard(suppressed: ['a@x.ro']), cc: ['a@x.ro']);
    }

    public function testPausedOrganizationCannotSendThroughThePlatformSender(): void
    {
        $org = (new Organization())->pauseEmailSending('9 of 100 emails bounced');
        try {
            $this->send($this->makeGuard(plan: LicenseManager::PLAN_BUSINESS), org: $org);
            self::fail('expected block');
        } catch (EmailSendBlockedException $e) {
            self::assertSame(EmailSendBlockedException::CODE_SENDING_PAUSED, $e->errorCode);
            self::assertSame(403, $e->httpStatus);
            self::assertTrue($e->isOrganizationWide());
        }

        // Its own SMTP server is its own reputation
        $this->send($this->makeGuard(ownSmtp: true), org: $org);

        $org->resumeEmailSending();
        $this->send($this->makeGuard(plan: LicenseManager::PLAN_BUSINESS), org: $org);
        self::assertNotNull($org->getEmailSendingResumedAt());
    }

    public function testAdministratorRaisesTheDailyCap(): void
    {
        $org = (new Organization())->setEmailDailyLimitOverride(4000);
        $guard = $this->makeGuard(plan: LicenseManager::PLAN_STARTER, sentLast24h: 3500);
        $this->send($guard, org: $org);
        self::assertSame(4000, $guard->getDailyLimit($org));
        self::assertSame(300, $guard->getPlanDailyLimit($org));

        $org->setEmailDailyLimitOverride(null);
        $this->expectException(EmailSendBlockedException::class);
        $this->send($guard, org: $org);
    }

    public function testPlatformSenderNeverGoesAboveItsCeiling(): void
    {
        $org = (new Organization())->setEmailDailyLimitOverride(20000);
        $guard = $this->makeGuard(plan: LicenseManager::PLAN_BUSINESS, sentLast24h: OutboundEmailGuard::PLATFORM_SENDER_CEILING);
        self::assertSame(OutboundEmailGuard::PLATFORM_SENDER_CEILING, $guard->getDailyLimit($org));

        try {
            $this->send($guard, org: $org);
            self::fail('expected block');
        } catch (EmailSendBlockedException $e) {
            self::assertSame(EmailSendBlockedException::CODE_DAILY_LIMIT, $e->errorCode);
            self::assertStringContainsString('own domain', $e->getMessage());
        }

        // The same override holds in full once the organization has its own SMTP server
        self::assertSame(20000, $this->makeGuard(ownSmtp: true)->getDailyLimit($org));
    }

    public function testQueuedEmailSkipsTheBurstLimiterAndKeepsTheDailyCap(): void
    {
        $this->send($this->makeGuard(burstAccepted: false), queued: true);
        $this->addToAssertionCount(1);

        $this->expectException(EmailSendBlockedException::class);
        $this->send($this->makeGuard(burstAccepted: false, sentLast24h: 30), queued: true);
    }

    public function testQueuedEmailIsCheckedAgainBeforeItLeaves(): void
    {
        $company = (new Company())->setOrganization(new Organization());
        $this->makeGuard()->assertStillAllowed($company, 'invoice', 'client@example.com', null, null);

        $paused = (new Company())->setOrganization((new Organization())->pauseEmailSending('complaints'));
        try {
            $this->makeGuard()->assertStillAllowed($paused, 'invoice', 'client@example.com', null, null);
            self::fail('expected block');
        } catch (EmailSendBlockedException $e) {
            self::assertSame(EmailSendBlockedException::CODE_SENDING_PAUSED, $e->errorCode);
        }

        $this->expectException(EmailSendBlockedException::class);
        $this->makeGuard(suppressed: ['client@example.com'])->assertStillAllowed($company, 'invoice', 'client@example.com', null, null);
    }

    public function testTooManyRecipients(): void
    {
        try {
            $this->send($this->makeGuard(), cc: ['a@x.ro', 'b@x.ro', 'c@x.ro'], bcc: ['d@x.ro', 'e@x.ro']);
            self::fail('expected block');
        } catch (EmailSendBlockedException $e) {
            self::assertSame(EmailSendBlockedException::CODE_TOO_MANY_RECIPIENTS, $e->errorCode);
            self::assertSame(400, $e->httpStatus);
        }
    }

    public function testPlanWithoutEmailSending(): void
    {
        try {
            $this->send($this->makeGuard(plan: LicenseManager::PLAN_EXPIRED, canSend: false));
            self::fail('expected block');
        } catch (EmailSendBlockedException $e) {
            self::assertSame(EmailSendBlockedException::CODE_PLAN_LIMIT, $e->errorCode);
            self::assertSame(402, $e->httpStatus);
        }
    }

    public function testBurstLimitReturnsRetryAfter(): void
    {
        try {
            $this->send($this->makeGuard(burstAccepted: false));
            self::fail('expected block');
        } catch (EmailSendBlockedException $e) {
            self::assertSame(EmailSendBlockedException::CODE_RATE_LIMIT, $e->errorCode);
            self::assertSame(429, $e->httpStatus);
            self::assertGreaterThan(0, $e->retryAfter);
        }
    }

    public function testFreemiumDailyCap(): void
    {
        $this->send($this->makeGuard(sentLast24h: 29));
        $this->addToAssertionCount(1);

        try {
            $this->send($this->makeGuard(sentLast24h: 30));
            self::fail('expected block');
        } catch (EmailSendBlockedException $e) {
            self::assertSame(EmailSendBlockedException::CODE_DAILY_LIMIT, $e->errorCode);
        }
    }

    public function testPaidPlanHasHigherDailyCap(): void
    {
        $this->send($this->makeGuard(plan: LicenseManager::PLAN_PROFESSIONAL, sentLast24h: 500));
        $this->addToAssertionCount(1);
    }

    public function testRecipientMustBeAClient(): void
    {
        try {
            $this->send($this->makeGuard(), to: 'victim@bigpond.com');
            self::fail('expected block');
        } catch (EmailSendBlockedException $e) {
            self::assertSame(EmailSendBlockedException::CODE_RECIPIENT_NOT_CLIENT, $e->errorCode);
            self::assertSame(422, $e->httpStatus);
        }
    }

    public function testCcMustBeAClientToo(): void
    {
        $this->expectException(EmailSendBlockedException::class);
        $this->send($this->makeGuard(), cc: ['stranger@example.org']);
    }

    public function testClientMatchIsCaseInsensitiveAndSenderMayCopyThemselves(): void
    {
        $this->send($this->makeGuard(), to: 'Client@Example.com', cc: ['me@storno.ro']);
        $this->addToAssertionCount(1);
    }

    public function testOwnSmtpStillRequiresClientRecipients(): void
    {
        $this->expectException(EmailSendBlockedException::class);
        $this->send($this->makeGuard(ownSmtp: true), to: 'victim@bigpond.com');
    }

    public function testInactiveOrganizationCannotSend(): void
    {
        $guard = $this->makeGuard();
        $org = (new Organization())->setIsActive(false);
        $company = (new Company())->setOrganization($org);

        $this->expectException(EmailSendBlockedException::class);
        $this->expectExceptionMessageMatches('/disabled for this organization/');
        $guard->assertCanSend($company, new User(), 'invoice', 'client@example.com', null, null, 'Factura FCT0001', 'Buna ziua');
    }
}
