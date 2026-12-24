<?php

namespace App\Scheduler;

use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

#[AsSchedule('default')]
class AppScheduleProvider implements ScheduleProviderInterface
{
    public function __construct(
        private CacheInterface $cache,
        private LockFactory $lockFactory,
    ) {
    }

    public function getSchedule(): Schedule
    {
        return (new Schedule())
            ->stateful($this->cache)
            // One scheduler consumer at a time: a second app replica waits on the shared lock instead of
            // running every job twice. LOCK_DSN must be the shared Redis store in prod (.env.prod).
            ->lock($this->lockFactory->createLock('scheduler_default'))
            // After a restart run each missed job once, not once per missed slot.
            ->processOnlyLastMissedRun(true)
            // e-Factura — every 5 minutes
            ->add(RecurringMessage::cron('*/5 * * * *', new RunCommandMessage('app:efactura:check-status')))
            ->add(RecurringMessage::cron('*/5 * * * *', new RunCommandMessage('app:efactura:submit-scheduled')))
            ->add(RecurringMessage::cron('*/5 * * * *', new RunCommandMessage('app:invoice:send-scheduled-emails')))
            // Every 30 minutes: --async queues one message per company that can sync, the workers do the syncing
            ->add(RecurringMessage::cron('*/30 * * * *', new RunCommandMessage('app:efactura:sync --async')))
            // ANAF token refresh — every 12 hours (tokens last ~7 days, refresh when < 5 days remaining)
            ->add(RecurringMessage::cron('0 */12 * * *', new RunCommandMessage('app:anaf:refresh-tokens')))
            ->add(RecurringMessage::cron('15 4 * * 0', new RunCommandMessage('app:anaf:update-validators')))
            // ANAF form versions (versiuni.xml) — daily, so a changed form is known before a filing is rejected
            ->add(RecurringMessage::cron('30 5 * * *', new RunCommandMessage('app:anaf:form-versions')))
            ->add(RecurringMessage::cron('45 4 * * 0', new RunCommandMessage('app:anaf:nomenclator:sync')))
            // Mobile update gate follows the app stores — hourly
            ->add(RecurringMessage::cron('20 * * * *', new RunCommandMessage('app:mobile:sync-store-versions')))
            // License sync — every 6 hours
            ->add(RecurringMessage::cron('0 */6 * * *', new RunCommandMessage('app:license:sync')))
            // Usage counts of a self-hosted install, sent to the SaaS; does nothing on the SaaS or with TELEMETRY_ENABLED=false
            ->add(RecurringMessage::cron('17 3 * * *', new RunCommandMessage('app:telemetry:report')))
            // Recurring invoices — daily 1 AM
            ->add(RecurringMessage::cron('0 1 * * *', new RunCommandMessage('app:invoice:process-recurring')))
            // Notifications — daily
            ->add(RecurringMessage::cron('0 8 * * *', new RunCommandMessage('app:notifications:token-expiry')))
            ->add(RecurringMessage::cron('30 8 * * *', new RunCommandMessage('app:notifications:anaf-deadline')))
            ->add(RecurringMessage::cron('45 8 * * *', new RunCommandMessage('app:notifications:anaf-missing-token')))
            // Fiscal calendar — 7 / 3 / 1 days before an unfiled declaration deadline
            ->add(RecurringMessage::cron('20 8 * * *', new RunCommandMessage('app:notifications:fiscal-deadlines')))
            // Filed is not paid: the day before and on the due date, remind the payment of a filed D100 / D112 / D300 / D301 / D398
            ->add(RecurringMessage::cron('5 8 * * *', new RunCommandMessage('app:notifications:payment-due')))
            ->add(RecurringMessage::cron('15 8 * * *', new RunCommandMessage('app:dosare:remind')))
            // OSS: the D398 draft for the quarter that just closed, for companies under the scheme (nothing is filed)
            ->add(RecurringMessage::cron('10 8 * * *', new RunCommandMessage('app:declarations:oss-draft')))
            // 21 and 7 days before a quarter closes: estimated profit tax, reinvested-profit and sponsorship headroom
            ->add(RecurringMessage::cron('35 8 * * *', new RunCommandMessage('app:notifications:quarter-planning')))
            // Fleet / expiry items — at remindDaysBefore, 7, 1 and 0 days before RCA, ITP, rovinietă, certificates … expire
            ->add(RecurringMessage::cron('25 8 * * *', new RunCommandMessage('app:notifications:expiries')))
            // Partner verification — re-check clients / suppliers at ANAF / VIES after 30 days
            ->add(RecurringMessage::cron('40 6 * * *', new RunCommandMessage('app:partners:verify-stale')))
            ->add(RecurringMessage::cron('0 9 * * *', new RunCommandMessage('app:notifications:due-invoices')))
            // Overdue reminders to clients — daily at 09:30, for the companies that turned them on
            ->add(RecurringMessage::cron('30 9 * * *', new RunCommandMessage('app:invoice:send-overdue-reminders')))
            ->add(RecurringMessage::cron('0 10 * * *', new RunCommandMessage('app:proforma:process-expiry')))
            // Monthly reports — 1st of month
            ->add(RecurringMessage::cron('0 8 1 * *', new RunCommandMessage('app:report:monthly-summary')))
            // Weekly cleanup — Sunday
            ->add(RecurringMessage::cron('0 2 * * 0', new RunCommandMessage('app:user:clear-unconfirmed')))
            ->add(RecurringMessage::cron('0 3 * * 0', new RunCommandMessage('app:archive:cleanup')))
            ->add(RecurringMessage::cron('30 3 * * 0', new RunCommandMessage('app:spv:cleanup')))
            // Closes sign requests nobody answered (their files go with them) and purges old signed copies
            ->add(RecurringMessage::cron('*/10 * * * *', new RunCommandMessage('app:remote-signing:cleanup')))
            // Daily notification table trim — 03:30 UTC, low-traffic window
            ->add(RecurringMessage::cron('30 3 * * *', new RunCommandMessage('app:notifications:cleanup')))
            // Monthly audit log purge — 1st of month
            ->add(RecurringMessage::cron('0 4 1 * *', new RunCommandMessage('app:audit-log:purge')))
            // app:logs:purge (retention for webhook deliveries, telemetry, login history, lifecycle
            // email logs) is not scheduled: it deletes rows for good, so it runs only once the
            // retention periods are agreed. Run it by hand, or add it here at a quiet hour.
            // API usage counters (admin API usage page) — keeps 90 days, daily
            ->add(RecurringMessage::cron('50 3 * * *', new RunCommandMessage('app:api-usage:purge')))
            // Expired OAuth2 codes and tokens — daily
            ->add(RecurringMessage::cron('10 4 * * *', new RunCommandMessage('app:oauth2:cleanup')))
            // Monthly EU VAT rates refresh from GitHub — 1st of month
            ->add(RecurringMessage::cron('0 5 1 * *', new RunCommandMessage('app:vat-rates:sync')))
            // Lifecycle emails — SaaS only; all commands self-gate via EditionService
            ->add(RecurringMessage::cron('0 10 * * 1', new RunCommandMessage('app:lifecycle:re-engagement-emails')))
            ->add(RecurringMessage::cron('0 9 * * *', new RunCommandMessage('app:billing:trial-expiration-reminders')))
            ->add(RecurringMessage::cron('0 9 * * *', new RunCommandMessage('app:billing:dunning-reminders')))
            ->add(RecurringMessage::cron('0 9 * * *', new RunCommandMessage('app:lifecycle:account-without-login-reminder')))
            ->add(RecurringMessage::cron('0 * * * *', new RunCommandMessage('app:lifecycle:first-company-created-email')))
            ->add(RecurringMessage::cron('0 * * * *', new RunCommandMessage('app:lifecycle:first-invoice-created-email')))
            ->add(RecurringMessage::cron('0 9 * * *', new RunCommandMessage('app:lifecycle:trial-ended-email')))
            ->add(RecurringMessage::cron('0 9 * * *', new RunCommandMessage('app:lifecycle:feature-highlight-drip')))
            // Insights summaries follow invoice writes through the queue; this rewrites the last two months
            // every night so a write that bypassed the ORM or a lost message cannot leave them wrong.
            ->add(RecurringMessage::cron('40 2 * * *', new RunCommandMessage('app:insights:rebuild --months=2')));
    }
}
