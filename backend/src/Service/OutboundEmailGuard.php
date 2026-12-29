<?php

namespace App\Service;

use App\Entity\Company;
use App\Entity\Organization;
use App\Entity\User;
use App\Exception\EmailSendBlockedException;
use App\Repository\ClientRepository;
use App\Repository\EmailLogRepository;
use App\Repository\EmailSuppressionRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Abuse guard for user-composed document emails (invoice, delivery note, receipt).
 *
 * Every check runs before the message is handed to the platform mailer:
 *  - every recipient must be a client of the company (or the company / sender itself)
 *  - no recipient is on the suppression list (a mailbox that bounced for good)
 *  - plan must allow email sending
 *  - at most MAX_RECIPIENTS addresses per message (to + cc + bcc)
 *  - the organization is not paused for a high bounce or complaint rate
 *  - per-user burst limiter (sliding window, plan-aware), skipped for queued emails:
 *    the queue spaces them out by itself
 *  - per-organization rolling 24h cap, counted from email_log: the plan default or the
 *    value an administrator set, never above PLATFORM_SENDER_CEILING on the platform sender
 *  - subject/body must not look like phishing or carry active HTML
 *
 * Organizations that relay through their own SMTP server (white-label) skip the pause,
 * the burst limiter and the phrase filter: their reputation, their rules. They keep a
 * high daily cap, so a stolen account cannot send without end.
 */
class OutboundEmailGuard
{
    public const DOCUMENT_CATEGORIES = ['invoice', 'delivery_note', 'receipt', 'payment_reminder', 'statement'];

    public const MAX_RECIPIENTS = 5;

    /** Rolling 24h cap per organization, by effective plan. */
    private const DAILY_LIMITS = [
        LicenseManager::PLAN_FREEMIUM => 30,
        LicenseManager::PLAN_STARTER => 300,
        LicenseManager::PLAN_PROFESSIONAL => 1000,
        LicenseManager::PLAN_BUSINESS => 3000,
    ];

    /**
     * Most document emails an organization may send in 24h through the platform sender,
     * whatever an administrator sets. Above it the organization sends from its own domain.
     */
    public const PLATFORM_SENDER_CEILING = 5000;

    /** Default rolling 24h cap for an organization that sends through its own SMTP server. */
    public const OWN_SENDER_DAILY_LIMIT = 50000;

    /** Highest value an administrator can set for an organization with its own SMTP server. */
    public const OWN_SENDER_CEILING = 500000;

    private const PAID_PLANS = [
        LicenseManager::PLAN_STARTER,
        LicenseManager::PLAN_PROFESSIONAL,
        LicenseManager::PLAN_BUSINESS,
    ];

    /** Lower-cased phrases that never belong in an invoice / delivery note / receipt email. */
    private const BLOCKED_PHRASES = [
        'wallet', 'crypto', 'bitcoin', 'ethereum', 'usdt', 'seed phrase', 'recovery phrase',
        'private key', 'metamask', 'trust wallet', 'coinbase', 'binance', 'blockchain',
        'verify your account', 'confirm your account', 'confirm your identity', 'verify your identity',
        'account security', 'security check', 'security verification', 'unusual activity',
        'unusual sign-in', 'your account has been', 'your account will be', 'login attempt',
        'kontosicherheit', 'sicherheitsüberprüfung', 'sicherheitsueberpruefung', 'sicherheitskontrolle',
        'bestätigung erforderlich', 'bestaetigung erforderlich', 'maßnahme erforderlich', 'massnahme erforderlich',
        'ihr konto wurde', 'ihr konto wird',
        'your email subject here', 'lottery', 'you have won', 'claim your',
    ];

    private const BLOCKED_HTML = ['<script', '<iframe', '<form', '<object', '<embed', 'javascript:'];

    public function __construct(
        private readonly LicenseManager $licenseManager,
        private readonly MailerConfigResolver $mailerConfigResolver,
        private readonly EmailLogRepository $emailLogRepository,
        private readonly ClientRepository $clientRepository,
        private readonly EmailSuppressionRepository $suppressionRepository,
        private readonly RateLimiterFactoryInterface $documentEmailFreeLimiter,
        private readonly RateLimiterFactoryInterface $documentEmailPaidLimiter,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @param string[]|null $cc
     * @param string[]|null $bcc
     * @param bool          $queued the email goes through the queue, which paces it: no burst limiter
     *
     * @throws EmailSendBlockedException
     */
    public function assertCanSend(
        ?Company $company,
        ?User $sentBy,
        string $category,
        string $to,
        ?array $cc,
        ?array $bcc,
        string $subject,
        string $body,
        bool $queued = false,
    ): void {
        $org = $company?->getOrganization();
        $addresses = array_values(array_filter(array_map('trim', [$to, ...($cc ?? []), ...($bcc ?? [])])));
        $recipients = \count($addresses);
        if ($recipients > self::MAX_RECIPIENTS) {
            $this->block($org, $sentBy, $category, 'recipients', ['count' => $recipients]);
            throw new EmailSendBlockedException(
                sprintf('A document email can have at most %d recipients (to, cc and bcc combined).', self::MAX_RECIPIENTS),
                EmailSendBlockedException::CODE_TOO_MANY_RECIPIENTS,
                Response::HTTP_BAD_REQUEST,
            );
        }

        $haystack = mb_strtolower($subject . "\n" . $body);
        foreach (self::BLOCKED_HTML as $needle) {
            if (str_contains($haystack, $needle)) {
                $this->block($org, $sentBy, $category, 'html', ['needle' => $needle]);
                throw new EmailSendBlockedException(
                    'The email body contains HTML that is not allowed.',
                    EmailSendBlockedException::CODE_CONTENT_BLOCKED,
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }
        }

        if ($company) {
            $this->assertRecipientsAreClients($company, $sentBy, $category, $addresses);
        }

        $this->assertNotSuppressed($org, $sentBy, $category, $addresses);

        if (!$org) {
            return;
        }

        if (!$org->isActive()) {
            $this->block($org, $sentBy, $category, 'org_inactive', []);
            throw new EmailSendBlockedException(
                'Email sending is disabled for this organization.',
                EmailSendBlockedException::CODE_PLAN_LIMIT,
                Response::HTTP_FORBIDDEN,
            );
        }

        if (!$this->licenseManager->canSendEmails($org)) {
            throw new EmailSendBlockedException(
                'Email sending is not available on your plan.',
                EmailSendBlockedException::CODE_PLAN_LIMIT,
                Response::HTTP_PAYMENT_REQUIRED,
            );
        }

        // Own SMTP relay: the platform sender reputation is not at stake, only the volume is capped.
        if ($this->usesOwnSender($org)) {
            $this->assertUnderDailyLimit($org, $sentBy, $category, $recipients);

            return;
        }

        $this->assertNotPaused($org, $sentBy, $category);

        if (preg_match('/[<>\r\n]/', $subject)) {
            $this->block($org, $sentBy, $category, 'subject', ['subject' => mb_substr($subject, 0, 120)]);
            throw new EmailSendBlockedException(
                'The email subject contains characters that are not allowed.',
                EmailSendBlockedException::CODE_CONTENT_BLOCKED,
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        foreach (self::BLOCKED_PHRASES as $phrase) {
            if (str_contains($haystack, $phrase)) {
                $this->block($org, $sentBy, $category, 'phrase', ['phrase' => $phrase, 'subject' => mb_substr($subject, 0, 120)]);
                throw new EmailSendBlockedException(
                    'The email content was rejected by our abuse filter. Document emails must describe the attached document.',
                    EmailSendBlockedException::CODE_CONTENT_BLOCKED,
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }
        }

        $plan = $this->licenseManager->getEffectivePlan($org);
        $paid = \in_array($plan, self::PAID_PLANS, true);

        if ($sentBy && !$queued) {
            $factory = $paid ? $this->documentEmailPaidLimiter : $this->documentEmailFreeLimiter;
            $limit = $factory->create('user:' . $sentBy->getId())->consume();
            if (!$limit->isAccepted()) {
                $retryAfter = max(1, $limit->getRetryAfter()->getTimestamp() - time());
                $this->block($org, $sentBy, $category, 'burst', ['retryAfter' => $retryAfter]);
                throw new EmailSendBlockedException(
                    'Too many emails sent in a short time. Please wait a few minutes and try again.',
                    EmailSendBlockedException::CODE_RATE_LIMIT,
                    Response::HTTP_TOO_MANY_REQUESTS,
                    $retryAfter,
                );
            }
        }

        $this->assertUnderDailyLimit($org, $sentBy, $category, $recipients);
    }

    /**
     * The checks that can change between the moment an email is queued and the moment it
     * leaves: the organization was paused or deactivated, a recipient bounced for good.
     *
     * @param string[]|null $cc
     * @param string[]|null $bcc
     *
     * @throws EmailSendBlockedException
     */
    public function assertStillAllowed(?Company $company, string $category, string $to, ?array $cc, ?array $bcc): void
    {
        $org = $company?->getOrganization();
        $addresses = array_values(array_filter(array_map('trim', [$to, ...($cc ?? []), ...($bcc ?? [])])));

        $this->assertNotSuppressed($org, null, $category, $addresses);

        if (!$org) {
            return;
        }

        if (!$org->isActive()) {
            $this->block($org, null, $category, 'org_inactive', []);
            throw new EmailSendBlockedException(
                'Email sending is disabled for this organization.',
                EmailSendBlockedException::CODE_PLAN_LIMIT,
                Response::HTTP_FORBIDDEN,
            );
        }

        if (!$this->usesOwnSender($org)) {
            $this->assertNotPaused($org, null, $category);
        }
    }

    public function usesOwnSender(Organization $org): bool
    {
        return $this->mailerConfigResolver->resolve($org) !== null;
    }

    /** @param string[] $addresses */
    private function assertNotSuppressed(?Organization $org, ?User $sentBy, string $category, array $addresses): void
    {
        $suppressed = $this->suppressionRepository->findSuppressed($addresses);
        if ($suppressed === []) {
            return;
        }

        $this->block($org, $sentBy, $category, 'suppressed', ['recipient' => $suppressed[0]]);
        throw new EmailSendBlockedException(
            sprintf('%s rejected an earlier email: the mailbox does not exist. Correct the address on the client before sending again.', $suppressed[0]),
            EmailSendBlockedException::CODE_RECIPIENT_SUPPRESSED,
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }

    private function assertNotPaused(Organization $org, ?User $sentBy, string $category): void
    {
        if (!$org->isEmailSendingPaused()) {
            return;
        }

        $this->block($org, $sentBy, $category, 'paused', ['reason' => $org->getEmailSendingPausedReason()]);
        throw new EmailSendBlockedException(
            'Email sending is paused for this organization: too many emails were rejected or reported as spam. Contact support to resume it.',
            EmailSendBlockedException::CODE_SENDING_PAUSED,
            Response::HTTP_FORBIDDEN,
        );
    }

    private function assertUnderDailyLimit(Organization $org, ?User $sentBy, string $category, int $recipients): void
    {
        $dailyLimit = $this->getDailyLimit($org);
        $since = new \DateTimeImmutable('-24 hours');
        $sentToday = $this->emailLogRepository->countByOrganizationSince($org, $since, self::DOCUMENT_CATEGORIES);
        if ($sentToday + $recipients <= $dailyLimit) {
            return;
        }

        $ownSender = $this->usesOwnSender($org);
        $this->block($org, $sentBy, $category, 'daily', ['sent' => $sentToday, 'limit' => $dailyLimit, 'ownSender' => $ownSender]);

        $message = sprintf('Daily email limit reached (%d document emails per 24 hours).', $dailyLimit);
        if (!$ownSender && $dailyLimit >= self::PLATFORM_SENDER_CEILING) {
            $message .= ' Above this volume, emails are sent from your own domain: set up your SMTP server under email settings.';
        }

        throw new EmailSendBlockedException(
            $message,
            EmailSendBlockedException::CODE_DAILY_LIMIT,
            Response::HTTP_TOO_MANY_REQUESTS,
            3600,
        );
    }

    /**
     * Document emails may only go to addresses the company already has on file:
     * a client's email, the company's own email, or the sending user's email.
     *
     * @param string[] $addresses
     */
    private function assertRecipientsAreClients(Company $company, ?User $sentBy, string $category, array $addresses): void
    {
        $own = array_filter([
            mb_strtolower((string) $company->getEmail()),
            mb_strtolower((string) $sentBy?->getEmail()),
        ]);
        $allowed = array_merge($own, $this->clientRepository->findMatchingClientEmails($company, $addresses));

        foreach ($addresses as $address) {
            if (!\in_array(mb_strtolower($address), $allowed, true)) {
                $this->block($company->getOrganization(), $sentBy, $category, 'not_client', ['recipient' => $address]);
                throw new EmailSendBlockedException(
                    sprintf('%s is not one of your clients. Add the address to a client before emailing it.', $address),
                    EmailSendBlockedException::CODE_RECIPIENT_NOT_CLIENT,
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }
        }
    }

    /** The rolling 24h cap in force for the organization. */
    public function getDailyLimit(Organization $org): int
    {
        $override = $org->getEmailDailyLimitOverride();

        if ($this->usesOwnSender($org)) {
            return min($override ?? self::OWN_SENDER_DAILY_LIMIT, self::OWN_SENDER_CEILING);
        }

        return min($override ?? $this->getPlanDailyLimit($org), self::PLATFORM_SENDER_CEILING);
    }

    public function getPlanDailyLimit(Organization $org): int
    {
        $plan = $this->licenseManager->getEffectivePlan($org);

        return self::DAILY_LIMITS[$plan] ?? self::DAILY_LIMITS[LicenseManager::PLAN_FREEMIUM];
    }

    /** Highest daily cap an administrator may set for the organization. */
    public function getDailyLimitCeiling(Organization $org): int
    {
        return $this->usesOwnSender($org) ? self::OWN_SENDER_CEILING : self::PLATFORM_SENDER_CEILING;
    }

    public function countSentLast24h(Organization $org): int
    {
        return $this->emailLogRepository->countByOrganizationSince($org, new \DateTimeImmutable('-24 hours'), self::DOCUMENT_CATEGORIES);
    }

    private function block(?Organization $org, ?User $user, string $category, string $reason, array $context): void
    {
        $this->logger->warning('Outbound document email blocked', $context + [
            'reason' => $reason,
            'category' => $category,
            'organizationId' => $org?->getId(),
            'userId' => $user?->getId(),
            'userEmail' => $user?->getEmail(),
        ]);
    }
}
