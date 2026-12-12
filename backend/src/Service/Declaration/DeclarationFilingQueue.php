<?php

declare(strict_types=1);

namespace App\Service\Declaration;

use App\Entity\Company;
use App\Entity\TaxDeclaration;
use App\Enum\DeclarationStatus;
use App\Event\Declaration\DeclarationRetryExhaustedEvent;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Declarations waiting for the local agent to file them. Only the agent holds the qualified
 * certificate ANAF asks for, so the API and MCP only queue; the agent's monitor asks for the due
 * ones, files them and reports back. An ANAF server error puts the declaration back in the queue
 * with a growing pause, up to RETRY_DELAYS_MINUTES; after that it stays in error and the owner
 * is told.
 */
class DeclarationFilingQueue
{
    /** 8 retries over about 24 hours, so a one-day ANAF outage is covered. */
    public const RETRY_DELAYS_MINUTES = [15, 30, 60, 120, 240, 240, 240, 240];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly EventDispatcherInterface $eventDispatcher,
        #[Autowire(service: 'cache.app')]
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    public function queue(TaxDeclaration $declaration): void
    {
        $declaration->setStatus(DeclarationStatus::QUEUED);
        $declaration->setSubmitAttempts(0);
        $declaration->setNextAttemptAt(new \DateTimeImmutable());
        $declaration->setErrorMessage(null);
    }

    /** @return list<TaxDeclaration> */
    public function due(Company $company, int $limit = 20): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('d')
            ->from(TaxDeclaration::class, 'd')
            ->where('d.company = :company')
            ->andWhere('d.status = :queued')
            ->andWhere('d.nextAttemptAt IS NULL OR d.nextAttemptAt <= :now')
            ->andWhere('d.deletedAt IS NULL')
            ->setParameter('company', $company)
            ->setParameter('queued', DeclarationStatus::QUEUED)
            ->setParameter('now', new \DateTimeImmutable())
            ->orderBy('d.nextAttemptAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * ANAF failed on its side: queue again after the next pause, or give up after the last one.
     * Returns true when another attempt is scheduled.
     */
    public function retryLater(TaxDeclaration $declaration, string $reason): bool
    {
        $retry = $declaration->getSubmitAttempts() + 1;
        $delays = self::RETRY_DELAYS_MINUTES;

        if ($retry > count($delays)) {
            $declaration->setStatus(DeclarationStatus::ERROR);
            $declaration->setNextAttemptAt(null);
            $declaration->setErrorMessage(sprintf('%s Am reincercat automat de %d ori, fara succes. Trimite-o din nou cand ANAF functioneaza.', $reason, count($delays)));
            $this->entityManager->flush();
            $this->eventDispatcher->dispatch(new DeclarationRetryExhaustedEvent($declaration));

            return false;
        }

        $next = (new \DateTimeImmutable())->modify(sprintf('+%d minutes', $delays[$retry - 1]));
        $declaration->setStatus(DeclarationStatus::QUEUED);
        $declaration->setSubmitAttempts($retry);
        $declaration->setNextAttemptAt($next);
        $declaration->setErrorMessage(sprintf('%s Reincercam automat dupa %s (reincercarea %d din %d).', $reason, $next->setTimezone(new \DateTimeZone('Europe/Bucharest'))->format('H:i'), $retry, count($delays)));
        $this->entityManager->flush();

        return true;
    }

    /** The agent asked for this company's queue: remembered so a submit can say whether anyone is listening. */
    public function markPolled(Company $company): void
    {
        $item = $this->cache->getItem($this->pollKey($company));
        $item->set((new \DateTimeImmutable())->format(DATE_ATOM));
        $item->expiresAfter(7 * 86400);
        $this->cache->save($item);
    }

    /** Last time an agent asked for this company's queue, or null in the last week. */
    public function lastPolledAt(Company $company): ?\DateTimeImmutable
    {
        $item = $this->cache->getItem($this->pollKey($company));

        return $item->isHit() && is_string($item->get()) ? new \DateTimeImmutable($item->get()) : null;
    }

    /** An agent polled within the last hour; it wakes every 15 minutes. */
    public function agentListening(Company $company): bool
    {
        $at = $this->lastPolledAt($company);

        return $at !== null && $at > new \DateTimeImmutable('-1 hour');
    }

    private function pollKey(Company $company): string
    {
        return 'declaration_agent_poll_' . str_replace('-', '', (string) $company->getId());
    }

    /** The upload went through: the queue is done with it. */
    public function clear(TaxDeclaration $declaration): void
    {
        $declaration->setNextAttemptAt(null);
    }
}
