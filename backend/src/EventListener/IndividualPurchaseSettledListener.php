<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Invoice;
use App\Enum\InvoiceDirection;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * A person (persoana fizica) pays what they buy on the spot, so an invoice they receive is never
 * open: on every write it is kept settled for its full total, paid on its issue date unless a
 * payment date is already set. Covers every way in (SPV sync, import, manual entry, a later edit
 * of the total, payment recalculation).
 */
#[AsDoctrineListener(event: Events::onFlush)]
class IndividualPurchaseSettledListener
{
    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();

        foreach ([...$uow->getScheduledEntityInsertions(), ...$uow->getScheduledEntityUpdates()] as $entity) {
            if (!$entity instanceof Invoice || !self::appliesTo($entity)) {
                continue;
            }
            $total = $entity->getTotal();
            if (bccomp($entity->getAmountPaid(), $total, 2) === 0 && $entity->getPaidAt() !== null) {
                continue;
            }
            $entity->setAmountPaid($total);
            if ($entity->getPaidAt() === null) {
                $issued = $entity->getIssueDate();
                $entity->setPaidAt($issued !== null ? \DateTimeImmutable::createFromInterface($issued) : new \DateTimeImmutable());
            }
            $uow->recomputeSingleEntityChangeSet($em->getClassMetadata(Invoice::class), $entity);
        }
    }

    public static function appliesTo(Invoice $invoice): bool
    {
        return $invoice->getDirection() === InvoiceDirection::INCOMING
            && $invoice->getCompany()?->isIndividual() === true;
    }
}
