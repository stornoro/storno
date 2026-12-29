<?php

namespace App\MessageHandler;

use App\Entity\EmailLog;
use App\Enum\EmailStatus;
use App\Exception\EmailDeliveryFailedException;
use App\Message\SendDocumentEmailMessage;
use App\Repository\EmailLogRepository;
use App\Repository\EmailTemplateRepository;
use App\Service\InvoiceEmailService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Uid\Uuid;

/**
 * Sends one queued invoice email. A refusal by the mail server (throttling, a dropped
 * connection) puts the email back in the queue with a growing delay, MAX_ATTEMPTS times
 * in all. A block (paused organization, suppressed or unsubscribed recipient) is final.
 */
#[AsMessageHandler]
final class SendDocumentEmailHandler
{
    public const MAX_ATTEMPTS = 5;

    /** Seconds before attempts 2, 3, 4 and 5. */
    private const RETRY_DELAYS = [60, 300, 900, 3600];

    public function __construct(
        private readonly EmailLogRepository $emailLogRepository,
        private readonly EmailTemplateRepository $emailTemplateRepository,
        private readonly InvoiceEmailService $invoiceEmailService,
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(SendDocumentEmailMessage $message): void
    {
        if (!Uuid::isValid($message->emailLogId)) {
            return;
        }

        $emailLog = $this->emailLogRepository->find(Uuid::fromString($message->emailLogId));
        if (!$emailLog || $emailLog->getStatus() !== EmailStatus::QUEUED) {
            return;
        }

        $invoice = $emailLog->getInvoice();
        if (!$invoice || $invoice->getDeletedAt() !== null) {
            $this->fail($emailLog, 'The invoice no longer exists.');

            return;
        }

        $template = null;
        if ($message->templateId && Uuid::isValid($message->templateId)) {
            $template = $this->emailTemplateRepository->find(Uuid::fromString($message->templateId));
        }

        try {
            $this->invoiceEmailService->send(
                $invoice,
                (string) $emailLog->getToEmail(),
                $message->subject,
                $message->body,
                $emailLog->getCcEmails(),
                $emailLog->getBccEmails(),
                $template,
                $emailLog->getSentBy(),
                $emailLog->getCategory() ?? 'invoice',
                $emailLog->getTemplateUsed(),
                $emailLog,
            );
        } catch (EmailDeliveryFailedException $e) {
            $next = $message->attempt + 1;
            if ($next >= self::MAX_ATTEMPTS) {
                $this->logger->error('Queued document email failed for good', [
                    'emailLogId' => $message->emailLogId,
                    'attempts' => $next,
                    'error' => $e->getMessage(),
                ]);

                return;
            }

            // send() left the row as "failed". It is still waiting.
            $emailLog->setStatus(EmailStatus::QUEUED);
            $this->entityManager->flush();

            $delay = self::RETRY_DELAYS[$message->attempt] ?? 3600;
            $this->messageBus->dispatch(
                new SendDocumentEmailMessage($message->emailLogId, $message->subject, $message->body, $message->templateId, $next),
                [new DelayStamp(($delay + random_int(0, 30)) * 1000)],
            );
        } catch (\Throwable $e) {
            $this->fail($emailLog, $e->getMessage());
        }
    }

    private function fail(EmailLog $emailLog, string $reason): void
    {
        $emailLog->setStatus(EmailStatus::FAILED);
        $emailLog->setErrorMessage(mb_substr($reason, 0, 255));
        $this->entityManager->flush();
    }
}
