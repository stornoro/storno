<?php

declare(strict_types=1);

namespace App\Command\Efactura;

use App\Command\Support\CommandProgress;
use App\DTO\Sync\ParsedInvoice;
use App\Entity\DocumentEvent;
use App\Entity\Invoice;
use App\Enum\DocumentStatus;
use App\Service\Anaf\EFacturaXmlParser;
use App\Service\Anaf\PrepaidSettlement;
use App\Service\Storage\OrganizationStorageResolver;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Corrects invoices synced from e-Factura while the total was read from PayableAmount (what is
 * left to pay) instead of TaxInclusiveAmount (what the document is worth). An invoice paid in
 * advance was stored with total 0, one that carried an older balance with a total too large.
 *
 * Only looks at synced invoices whose total is not subtotal + VAT, reads the archived XML of
 * each and compares. Without --apply it writes nothing and prints one line per invoice:
 *
 *   fix      total is replaced, the declared advance becomes a payment (also next to existing
 *            payments, when the stored total was exactly the rest after the advance)
 *   review   the invoice has payments that do not fit that case, or was marked paid by hand;
 *            never written, someone has to look at it
 *   same     the XML agrees with the stored total (the difference has another cause)
 *   no-xml   the archived XML is missing or cannot be read
 *
 * Lines go to stdout (tab separated), progress to stderr. Fixed invoices leave the candidate
 * set, so a run can be stopped and started again at any point.
 */
#[AsCommand(
    name: 'app:efactura:repair-synced-totals',
    description: 'List (and with --apply correct) synced invoices whose total was taken from the amount left to pay',
)]
class RepairSyncedTotalsCommand extends Command implements SignalableCommandInterface
{
    private const BATCH = 100;

    private bool $stop = false;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly EFacturaXmlParser $xmlParser,
        private readonly OrganizationStorageResolver $storageResolver,
        private readonly FilesystemOperator $defaultStorage,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Write the corrections. Without it nothing is changed')
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'Only this company (uuid)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Stop after this many candidates', '0')
            ->addOption('after-invoice', null, InputOption::VALUE_REQUIRED, 'Continue after this invoice id (printed when a run is interrupted)');
    }

    public function getSubscribedSignals(): array
    {
        return \defined('SIGINT') ? [\SIGINT, \SIGTERM] : [];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        // Finish the invoice in hand, then stop; the loop checks the flag.
        $this->stop = true;

        return false;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $apply = (bool) $input->getOption('apply');
        $company = $input->getOption('company');
        $limit = max(0, (int) $input->getOption('limit'));
        $after = $input->getOption('after-invoice');

        $ids = $this->candidateIds($company, $after, $limit);

        $progress = new CommandProgress($output, 'efactura:repair-totals', count($ids));
        $progress->start(sprintf(
            '%s: %d synced invoices whose total is not subtotal + VAT%s%s',
            $apply ? 'APPLY' : 'dry run, nothing is written',
            count($ids),
            $company ? ' in company ' . $company : '',
            $after ? ', after invoice ' . $after : '',
        ));

        $output->writeln(implode("\t", ['action', 'invoice', 'company', 'direction', 'number', 'issued', 'stored_total', 'xml_total', 'advance', 'currency', 'reason']));

        $lastId = null;
        foreach (array_chunk($ids, self::BATCH) as $chunk) {
            foreach ($chunk as $id) {
                if ($this->stop) {
                    break 2;
                }
                $invoice = $this->em->find(Invoice::class, $id);
                if (!$invoice instanceof Invoice) {
                    $progress->advance();
                    continue;
                }
                $row = $this->examine($invoice, $apply);
                $output->writeln(implode("\t", $row));
                $progress->count($row[0]);
                $progress->advance();
                $lastId = (string) $invoice->getId();
            }

            if ($apply) {
                $this->em->flush();
            }
            $this->em->clear();
        }
        $progress->finish();

        $err = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        if ($this->stop && $lastId !== null) {
            if ($apply) {
                $this->em->flush();
            }
            $err->writeln(sprintf('Interrupted. Resume with: --after-invoice=%s%s', $lastId, $apply ? ' --apply' : ''));
        }

        $counters = $progress->counters();
        $err->writeln(sprintf(
            '%s %d, review %d, same %d, no-xml %d.',
            $apply ? 'Fixed' : 'Would fix',
            $counters['fix'] ?? 0,
            $counters['review'] ?? 0,
            $counters['same'] ?? 0,
            $counters['no-xml'] ?? 0,
        ));

        return Command::SUCCESS;
    }

    /**
     * Synced invoices only: one issued here computes its own total from its lines.
     *
     * @return list<Uuid>
     */
    private function candidateIds(?string $company, ?string $after, int $limit): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('i.id')
            ->from(Invoice::class, 'i')
            ->where('i.status = :status')
            ->andWhere('i.xmlPath IS NOT NULL')
            ->andWhere('i.anafMessageId IS NOT NULL')
            ->andWhere('ABS(i.total - i.subtotal - i.vatTotal) >= 0.01')
            ->setParameter('status', DocumentStatus::SYNCED)
            ->orderBy('i.id', 'ASC');
        if ($company) {
            $qb->andWhere('IDENTITY(i.company) = :company')->setParameter('company', Uuid::fromString($company));
        }
        if ($after) {
            $qb->andWhere('i.id > :after')->setParameter('after', Uuid::fromString($after));
        }
        if ($limit > 0) {
            $qb->setMaxResults($limit);
        }

        return array_map(static fn (array $row): Uuid => $row['id'], $qb->getQuery()->getResult());
    }

    /**
     * @return list<string> one output row, the action first
     */
    private function examine(Invoice $invoice, bool $apply): array
    {
        $stored = $invoice->getTotal();
        $row = static fn (string $action, string $xmlTotal = '', string $advance = '', string $reason = ''): array => [
            $action,
            (string) $invoice->getId(),
            (string) $invoice->getCompany()?->getId(),
            (string) $invoice->getDirection()?->value,
            (string) $invoice->getNumber(),
            (string) $invoice->getIssueDate()?->format('Y-m-d'),
            $stored,
            $xmlTotal,
            $advance,
            $invoice->getCurrency(),
            $reason,
        ];

        $xml = $this->readXml($invoice);
        if ($xml === null) {
            return $row('no-xml', reason: 'archived XML not found');
        }
        try {
            $parsed = $this->xmlParser->parse($xml);
        } catch (\Throwable $e) {
            return $row('no-xml', reason: 'XML cannot be parsed: ' . $e->getMessage());
        }
        if ($parsed->number !== null && $parsed->number !== $invoice->getNumber()) {
            return $row('no-xml', reason: 'archived XML is another document (' . $parsed->number . ')');
        }

        $xmlTotal = bcadd($parsed->total, '0', 2);
        $advance = PrepaidSettlement::amount($xmlTotal, $parsed->prepaidAmount);
        if (bccomp($xmlTotal, $stored, 2) === 0) {
            return $row('same', $xmlTotal, $advance);
        }

        // A payment row, or an amount paid on a positive total, was put there by a person or an
        // import against the wrong total. A zero or negative stored total settled itself.
        if (!$invoice->getPayments()->isEmpty()) {
            return $this->withPayments($invoice, $parsed, $xmlTotal, $advance, $apply, $row);
        }
        if (bccomp($stored, '0', 2) > 0 && (bccomp($invoice->getAmountPaid(), '0', 2) !== 0 || $invoice->getPaidAt() !== null)) {
            return $row('review', $xmlTotal, $advance, 'marked paid: ' . $invoice->getAmountPaid());
        }

        if ($apply) {
            $invoice->setTotal($xmlTotal);
            $invoice->setAmountPaid('0.00');
            $invoice->setPaidAt(null);
            $invoice->setPaymentMethod(null);
            if (bccomp($xmlTotal, '0', 2) <= 0) {
                // Same rule as the sync: a credit note or a zero document has nothing to pay.
                $invoice->setAmountPaid($xmlTotal);
                $issued = $invoice->getIssueDate();
                $invoice->setPaidAt($issued !== null ? \DateTimeImmutable::createFromInterface($issued) : new \DateTimeImmutable());
            } else {
                PrepaidSettlement::apply($invoice, $parsed);
            }

            $this->recordRepair($invoice, $stored, $xmlTotal, $advance);
        }

        return $row('fix', $xmlTotal, $advance);
    }

    /**
     * An invoice that already has payments is corrected in one case only: the stored total is
     * exactly what was left after the declared advance, and the payments do not exceed it. Then
     * the payments were right and only the advance is missing, so it is added next to them.
     * Anything else (a carried balance paid in full, a payment larger than the rest) is a
     * decision for a person.
     *
     * @param \Closure(string, string, string, string): list<string> $row
     *
     * @return list<string>
     */
    private function withPayments(Invoice $invoice, ParsedInvoice $parsed, string $xmlTotal, string $advance, bool $apply, \Closure $row): array
    {
        $stored = $invoice->getTotal();
        $count = $invoice->getPayments()->count();
        $paidRows = '0.00';
        foreach ($invoice->getPayments() as $payment) {
            $paidRows = bcadd($paidRows, $payment->getAmount(), 2);
        }

        $storedIsTheRest = bccomp($advance, '0', 2) > 0 && bccomp(bcsub($xmlTotal, $advance, 2), $stored, 2) === 0;
        if (!$storedIsTheRest || bccomp($paidRows, $stored, 2) > 0) {
            return $row('review', $xmlTotal, $advance, sprintf('has %d payment(s) of %s', $count, $paidRows));
        }

        if ($apply) {
            $paidAt = $invoice->getPaidAt();
            $method = $invoice->getPaymentMethod();
            $invoice->setTotal($xmlTotal);
            // null for a person's purchase: its listener keeps the invoice settled for the new total
            if (PrepaidSettlement::apply($invoice, $parsed) !== null) {
                $paid = bcadd($paidRows, $advance, 2);
                $invoice->setAmountPaid($paid);
                if (bccomp($paid, $xmlTotal, 2) >= 0) {
                    $issued = $invoice->getIssueDate();
                    $invoice->setPaidAt($paidAt ?? ($issued !== null ? \DateTimeImmutable::createFromInterface($issued) : new \DateTimeImmutable()));
                    $invoice->setPaymentMethod($method ?? $invoice->getPaymentMethod());
                } else {
                    $invoice->setPaidAt(null);
                    $invoice->setPaymentMethod($method);
                }
            }
            $this->recordRepair($invoice, $stored, $xmlTotal, $advance);
        }

        return $row('fix', $xmlTotal, $advance, sprintf('advance added next to %d payment(s) of %s', $count, $paidRows));
    }

    private function recordRepair(Invoice $invoice, string $stored, string $xmlTotal, string $advance): void
    {
        $event = new DocumentEvent();
        $event->setPreviousStatus($invoice->getStatus());
        $event->setNewStatus($invoice->getStatus());
        $event->setMetadata([
            'action' => 'total_repaired',
            'source' => 'app:efactura:repair-synced-totals',
            'previousTotal' => $stored,
            'total' => $xmlTotal,
            'advance' => $advance,
        ]);
        $invoice->addEvent($event);
    }

    /** The company's own storage first, then the platform one (where the scheduled sync writes). */
    private function readXml(Invoice $invoice): ?string
    {
        $path = (string) $invoice->getXmlPath();
        $storages = [$this->defaultStorage];
        try {
            $company = $invoice->getCompany();
            if ($company !== null) {
                array_unshift($storages, $this->storageResolver->resolveForCompany($company));
            }
        } catch (\Throwable) {
            // the company's storage is misconfigured; the platform copy is still worth a try
        }

        foreach ($storages as $storage) {
            try {
                if ($storage->fileExists($path)) {
                    return $storage->read($path);
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }
}
