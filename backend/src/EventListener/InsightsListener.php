<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Invoice;
use App\Entity\InvoiceLine;
use App\Entity\Payment;
use App\Enum\InvoiceDirection;
use App\Message\Insights\RefreshInsightsMessage;
use App\Service\Insights\InsightsAggregator;
use App\Util\LineItemKey;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\UnitOfWork;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Keeps the insights summary tables in step with the invoices.
 *
 * On flush it gives every written line its item (see LineItemKey) and notes which partner-months
 * the written invoices, lines and payments belong to, including the month or partner an invoice
 * was moved away from. After the flush it asks for those buckets to be rewritten: on the queue
 * in production, at once elsewhere.
 *
 * Writes that bypass the ORM are picked up by the nightly app:insights:rebuild. A failure here
 * must never fail the write itself.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
class InsightsListener
{
    /** @var array<string, array<string, array{type: string, partyId: ?string, month: string}>> company id → buckets */
    private array $pending = [];

    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        try {
            $em = $args->getObjectManager();
            $uow = $em->getUnitOfWork();

            foreach ([...$uow->getScheduledEntityInsertions(), ...$uow->getScheduledEntityUpdates()] as $entity) {
                if ($entity instanceof InvoiceLine && $this->tag($entity, $uow)) {
                    $uow->recomputeSingleEntityChangeSet($em->getClassMetadata(InvoiceLine::class), $entity);
                }
            }

            $written = [...$uow->getScheduledEntityInsertions(), ...$uow->getScheduledEntityUpdates(), ...$uow->getScheduledEntityDeletions()];
            foreach ($written as $entity) {
                if ($entity instanceof Invoice) {
                    $this->note($entity);
                    $this->noteBefore($entity, $uow);
                } elseif ($entity instanceof InvoiceLine || $entity instanceof Payment) {
                    $invoice = $entity->getInvoice();
                    if ($invoice instanceof Invoice) {
                        $this->note($invoice);
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Insights not updated for this write: {error}', ['error' => $e->getMessage()]);
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as $companyId => $buckets) {
            try {
                $this->bus->dispatch(new RefreshInsightsMessage((string) $companyId, array_values($buckets)));
            } catch (\Throwable $e) {
                $this->logger->warning('Insights refresh not dispatched: {error}', ['error' => $e->getMessage()]);
            }
        }
    }

    /** @return bool whether the line changed */
    private function tag(InvoiceLine $line, UnitOfWork $uow): bool
    {
        $invoice = $line->getInvoice();
        $companyId = $invoice?->getCompany()?->getId()?->toRfc4122();
        if ($invoice === null || $companyId === null) {
            return false;
        }
        // An untouched description keeps its item; only new lines and edited ones are parsed.
        $changes = $uow->getEntityChangeSet($line);
        if ($line->getItemHash() !== null && !isset($changes['description']) && !isset($changes['unitOfMeasure'])) {
            return false;
        }

        $parsed = LineItemKey::parse($line->getDescription());
        $scope = LineItemKey::scope($invoice->getDirection()?->value, $invoice->getSenderCif(), $invoice->getSupplier()?->getId()?->toRfc4122());

        return $line->setItem(
            LineItemKey::hash($companyId, $scope, $line->getUnitOfMeasure(), $parsed['key']),
            $parsed['periodFrom'],
            $parsed['periodTo'],
        );
    }

    private function note(Invoice $invoice): void
    {
        $this->add(
            $invoice->getCompany()?->getId()?->toRfc4122(),
            $invoice->getDirection(),
            $invoice->getDirection() === InvoiceDirection::INCOMING ? $invoice->getSupplier()?->getId()?->toRfc4122() : $invoice->getClient()?->getId()?->toRfc4122(),
            $invoice->getIssueDate(),
        );
    }

    /** The bucket an updated invoice was in before the change, when it moved to another one. */
    private function noteBefore(Invoice $invoice, UnitOfWork $uow): void
    {
        $changes = $uow->getEntityChangeSet($invoice);
        if (!isset($changes['issueDate']) && !isset($changes['client']) && !isset($changes['supplier']) && !isset($changes['direction'])) {
            return;
        }
        $before = static fn (string $field, mixed $current): mixed => array_key_exists($field, $changes) ? $changes[$field][0] : $current;

        $direction = $before('direction', $invoice->getDirection());
        $party = $direction === InvoiceDirection::INCOMING ? $before('supplier', $invoice->getSupplier()) : $before('client', $invoice->getClient());
        $this->add(
            $invoice->getCompany()?->getId()?->toRfc4122(),
            $direction instanceof InvoiceDirection ? $direction : null,
            is_object($party) && method_exists($party, 'getId') ? $party->getId()?->toRfc4122() : null,
            $before('issueDate', $invoice->getIssueDate()),
        );
    }

    private function add(?string $companyId, ?InvoiceDirection $direction, ?string $partyId, mixed $issueDate): void
    {
        if ($companyId === null || $direction === null || !$issueDate instanceof \DateTimeInterface) {
            return;
        }
        $type = $direction === InvoiceDirection::INCOMING ? InsightsAggregator::SUPPLIER : InsightsAggregator::CLIENT;
        $month = $issueDate->format('Y-m');
        $this->pending[$companyId][$type . '|' . ($partyId ?? InsightsAggregator::NO_PARTY) . '|' . $month] = ['type' => $type, 'partyId' => $partyId, 'month' => $month];
    }
}
