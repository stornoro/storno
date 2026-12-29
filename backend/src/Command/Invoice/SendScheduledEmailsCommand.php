<?php

namespace App\Command\Invoice;

use App\Exception\EmailSendBlockedException;
use App\Repository\EmailTemplateRepository;
use App\Repository\InvoiceRepository;
use App\Service\DocumentEmailQueue;
use App\Service\InvoiceEmailService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;

#[AsCommand(
    name: 'app:invoice:send-scheduled-emails',
    description: 'Queue the scheduled auto-emails of recurring invoices',
)]
class SendScheduledEmailsCommand extends Command
{
    /** Fetches per run: one more each time an organization turns out to be at its cap. */
    private const MAX_ROUNDS = 5;

    public function __construct(
        private readonly InvoiceRepository $invoiceRepository,
        private readonly InvoiceEmailService $emailService,
        private readonly DocumentEmailQueue $emailQueue,
        private readonly EmailTemplateRepository $emailTemplateRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        private readonly LockFactory $lockFactory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Max invoices to process per run', 500)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would be queued without queuing anything');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $limit = (int) $input->getOption('limit');
        $dryRun = $input->getOption('dry-run');

        $lock = $this->lockFactory->createLock('send-scheduled-emails', 300);
        if (!$lock->acquire()) {
            $io->warning('Another instance is already running. Skipping.');
            return Command::SUCCESS;
        }

        try {
            return $this->doExecute($io, $limit, $dryRun);
        } finally {
            $lock->release();
        }
    }

    private function doExecute(SymfonyStyle $io, int $limit, bool $dryRun): int
    {
        $now = new \DateTimeImmutable();
        $queued = 0;
        $skipped = 0;
        $errors = 0;
        $seen = 0;
        // Organizations at their daily cap or paused keep their invoices scheduled and
        // are left out of the next fetch, so the others still get their turn.
        $blockedOrgs = [];

        for ($round = 0; $round < self::MAX_ROUNDS && $seen < $limit; $round++) {
            $invoices = $this->invoiceRepository->findScheduledForEmail($now, $limit - $seen, array_keys($blockedOrgs));
            if ($invoices === []) {
                break;
            }
            if ($round === 0) {
                $io->text(sprintf('Found %d invoice(s) with scheduled emails.', \count($invoices)));
            }

            $blockedBefore = \count($blockedOrgs);

            foreach ($invoices as $invoice) {
                $seen++;
                $invoiceId = (string) $invoice->getId();
                $company = $invoice->getCompany();
                $orgId = (string) $company?->getOrganization()?->getId();
                if (isset($blockedOrgs[$orgId])) {
                    continue;
                }

                $recipient = $this->emailService->getDefaultRecipient($invoice);
                if (!$recipient) {
                    $io->text(sprintf('  Skipped: %s (number: %s), no recipient email', $invoiceId, $invoice->getNumber()));
                    if (!$dryRun) {
                        $invoice->setScheduledEmailAt(null);
                        $this->entityManager->flush();
                    }
                    $skipped++;
                    continue;
                }

                if ($dryRun) {
                    $io->text(sprintf(
                        '  [DRY RUN] Would queue: %s (number: %s, to: %s, scheduled: %s)',
                        $invoiceId,
                        $invoice->getNumber(),
                        $recipient,
                        $invoice->getScheduledEmailAt()?->format('c'),
                    ));
                    $queued++;
                    continue;
                }

                try {
                    $template = $company ? $this->emailTemplateRepository->findDefaultForCompany($company) : null;
                    $this->emailQueue->enqueueInvoice($invoice, $recipient, template: $template);

                    $invoice->setScheduledEmailAt(null);
                    $this->entityManager->flush();
                    $queued++;

                    $io->text(sprintf('  Queued: %s (number: %s, to: %s)', $invoiceId, $invoice->getNumber(), $recipient));
                } catch (EmailSendBlockedException $e) {
                    if ($e->isOrganizationWide()) {
                        $blockedOrgs[$orgId] = $e->errorCode;
                        $io->text(sprintf('  Waiting: organization %s (%s), its invoices stay scheduled', $orgId, $e->errorCode));
                        continue;
                    }

                    // The recipient or the text is refused for good: trying again every run changes nothing
                    $invoice->setScheduledEmailAt(null);
                    $this->entityManager->flush();
                    $skipped++;
                    $this->logger->warning('SendScheduledEmails: email for invoice {id} dropped: {error}', [
                        'id' => $invoiceId,
                        'number' => $invoice->getNumber(),
                        'code' => $e->errorCode,
                        'error' => $e->getMessage(),
                    ]);
                    $io->text(sprintf('  Dropped: %s (number: %s), %s', $invoiceId, $invoice->getNumber(), $e->errorCode));
                } catch (\Throwable $e) {
                    $errors++;
                    $this->logger->error('SendScheduledEmails: Failed to queue email for invoice {id}: {error}', [
                        'id' => $invoiceId,
                        'number' => $invoice->getNumber(),
                        'error' => $e->getMessage(),
                    ]);
                    $io->text(sprintf('  Error: %s (number: %s), %s', $invoiceId, $invoice->getNumber(), $e->getMessage()));
                }
            }

            // Another fetch only makes sense when this one found an organization to leave out
            if ($dryRun || \count($blockedOrgs) === $blockedBefore) {
                break;
            }
        }

        if ($seen === 0) {
            $io->info('No scheduled emails ready for sending.');

            return Command::SUCCESS;
        }

        if ($dryRun) {
            $io->success(sprintf('Dry run complete. %d email(s) would be queued, %d skipped (no recipient).', $queued, $skipped));
        } else {
            $io->success(sprintf(
                'Queued %d email(s). %d skipped, %d errors, %d organization(s) waiting (daily cap or pause).',
                $queued,
                $skipped,
                $errors,
                \count($blockedOrgs),
            ));
        }

        return $errors > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
