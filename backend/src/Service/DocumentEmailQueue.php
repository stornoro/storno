<?php

namespace App\Service;

use App\Entity\EmailLog;
use App\Entity\EmailTemplate;
use App\Entity\Invoice;
use App\Entity\Organization;
use App\Entity\User;
use App\Enum\EmailStatus;
use App\Exception\EmailSendBlockedException;
use App\Message\SendDocumentEmailMessage;
use App\Repository\EmailUnsubscribeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Accepts invoice emails for sending in the background.
 *
 * An accepted email is an EmailLog row with status "queued" (so it counts against the
 * daily cap at once) and a message on the "email" transport. Each organization gets its
 * own pace: its emails are spaced ORG_INTERVAL_MS apart, so a batch of thousands from one
 * organization leaves room for everybody else's.
 */
class DocumentEmailQueue
{
    /** Gap between two queued emails of the same organization: 2 per second. */
    public const ORG_INTERVAL_MS = 500;

    public function __construct(
        private readonly InvoiceEmailService $invoiceEmailService,
        private readonly OutboundEmailGuard $guard,
        private readonly EmailUnsubscribeRepository $unsubscribeRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface $messageBus,
        private readonly CacheItemPoolInterface $cache,
        private readonly string $mailFrom,
    ) {}

    /**
     * @throws EmailSendBlockedException when the guard refuses the email
     */
    public function enqueueInvoice(
        Invoice $invoice,
        string $to,
        ?string $subject = null,
        ?string $body = null,
        ?EmailTemplate $template = null,
        ?User $sentBy = null,
        ?string $batchId = null,
        string $category = 'invoice',
    ): EmailLog {
        $company = $invoice->getCompany();
        $content = $this->invoiceEmailService->resolveContent($invoice, $subject, $body, $template);

        $this->guard->assertCanSend($company, $sentBy, $category, $to, null, null, $content['subject'], $content['body'], queued: true);

        if ($this->unsubscribeRepository->isUnsubscribed($to, $company)) {
            throw new EmailSendBlockedException(
                sprintf('%s unsubscribed from the emails of this company.', $to),
                EmailSendBlockedException::CODE_RECIPIENT_UNSUBSCRIBED,
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $emailLog = (new EmailLog())
            ->setInvoice($invoice)
            ->setCompany($company)
            ->setToEmail($to)
            ->setSubject($content['subject'])
            ->setSentBy($sentBy)
            ->setTemplateUsed($template?->getName())
            ->setFromEmail($this->mailFrom)
            ->setFromName($company?->getName() ?: 'Storno.ro')
            ->setCategory($category)
            ->setBatchId($batchId)
            ->setStatus(EmailStatus::QUEUED);
        $this->entityManager->persist($emailLog);
        $this->entityManager->flush();

        $delay = $this->reserveSlot($company?->getOrganization());
        $this->messageBus->dispatch(
            new SendDocumentEmailMessage(
                (string) $emailLog->getId(),
                $subject,
                $body,
                $template?->getId() ? (string) $template->getId() : null,
            ),
            $delay > 0 ? [new DelayStamp($delay)] : [],
        );

        return $emailLog;
    }

    /**
     * Milliseconds to wait before this email may leave, given what the organization has
     * already queued. Two requests at the same instant can get the same slot. That doubles
     * the pace for a moment and breaks nothing.
     */
    private function reserveSlot(?Organization $org): int
    {
        if (!$org) {
            return 0;
        }

        $item = $this->cache->getItem('email_queue_slot_' . str_replace('-', '', (string) $org->getId()));
        $now = (int) floor(microtime(true) * 1000);
        $slot = max($now, $item->isHit() ? (int) $item->get() : 0);

        $item->set($slot + self::ORG_INTERVAL_MS);
        $item->expiresAfter(86400);
        $this->cache->save($item);

        return $slot - $now;
    }
}
