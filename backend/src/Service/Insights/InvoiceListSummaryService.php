<?php

declare(strict_types=1);

namespace App\Service\Insights;

use App\Entity\Company;
use App\Entity\Invoice;
use App\Enum\DocumentStatus;
use App\Enum\InvoiceDirection;
use App\Service\Cache\CompanyStatsCache;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The figures above the invoice list and the counts on its quick filters.
 *
 * Money is never added across currencies: every amount comes back grouped by currency.
 *
 * The quick filters are defined twice, here in SQL for the counts and in
 * InvoiceRepository::applyListStateFilters() in DQL for the list itself. Change both together;
 * InvoiceListSummaryTest checks that each count equals the length of the list it filters.
 *
 * - draft: status is draft.
 * - open: the invoice counts (InsightsAggregator::eligibleSql(): not deleted, not a draft,
 *   cancelled or rejected, not a proforma), paid_at is empty and total minus amount_paid is
 *   above zero. Credit notes and stornos have a negative balance and never count.
 * - partial: open, and amount_paid is above zero.
 * - overdue: open, and the due date is before today. An invoice can be partial and overdue.
 * - notSent (outgoing only): issued, a storno, or refunded, with no ANAF upload id and no ANAF
 *   answer yet. Invoices waiting for their scheduled automatic submission are included.
 * - rejected (outgoing only): status is rejected. ANAF refused it, or the upload failed before
 *   ANAF saw it (validation, missing token).
 */
final class InvoiceListSummaryService
{
    public const PAYMENT_STATES = ['open', 'partial', 'overdue'];
    public const EFACTURA_STATES = ['not_sent', 'rejected'];

    /** ANAF answers that mean the upload went through to a verdict. */
    private const ANSWERED = "('ok', 'validated', 'nok')";

    public function __construct(
        private readonly Connection $conn,
        private readonly CompanyStatsCache $statsCache,
    ) {
    }

    /** Open balance with a positive remainder, for an invoice row aliased `i`. */
    public static function openSql(string $a = 'i'): string
    {
        return "$a.paid_at IS NULL AND $a.total - $a.amount_paid > 0 AND " . InsightsAggregator::eligibleSql($a);
    }

    public static function notSentSql(string $a = 'i'): string
    {
        return "$a.direction = 'outgoing' AND $a.status IN ('issued', 'refund', 'refunded') AND $a.document_type <> 'proforma'"
            . " AND $a.anaf_upload_id IS NULL AND ($a.anaf_status IS NULL OR $a.anaf_status NOT IN " . self::ANSWERED . ')';
    }

    public static function rejectedSql(string $a = 'i'): string
    {
        return "$a.direction = 'outgoing' AND $a.status = 'rejected'";
    }

    /**
     * Open balance over every issue date and the net invoiced in the period, for one direction or
     * both. Each direction gets its own block, so what is owed to the company is never added to
     * what it owes.
     *
     * @return array<string, mixed>
     */
    public function summary(Company $company, ?string $direction, ?string $dateFrom, ?string $dateTo, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $directions = $direction !== null ? [$direction] : ['outgoing', 'incoming'];
        $companyId = $company->getId()->toRfc4122();
        $key = sprintf('invoice_list_summary|%s|%s|%s|%s', implode(',', $directions), $dateFrom ?? '', $dateTo ?? '', $today->format('Y-m-d'));

        $rows = $this->statsCache->get($companyId, $key, function () use ($companyId, $directions, $dateFrom, $dateTo, $today): array {
            $params = ['c' => $companyId, 'today' => $today->format('Y-m-d'), 'd' => $directions];
            $types = ['d' => ArrayParameterType::STRING];

            $open = $this->conn->fetchAllAssociative(
                'SELECT i.direction, i.currency,
                        SUM(i.total - i.amount_paid) AS amount, COUNT(*) AS invoices,
                        COALESCE(SUM(CASE WHEN i.due_date < :today THEN i.total - i.amount_paid ELSE 0 END), 0) AS overdue_amount,
                        COALESCE(SUM(i.due_date < :today), 0) AS overdue_invoices,
                        MIN(CASE WHEN i.due_date < :today THEN i.due_date END) AS oldest_overdue
                 FROM invoice i
                 WHERE i.company_id = :c AND i.direction IN (:d) AND ' . self::openSql() . '
                 GROUP BY i.direction, i.currency',
                $params,
                $types,
            );

            [$period, $periodParams] = $this->periodSql($dateFrom, $dateTo);
            $invoiced = $this->conn->fetchAllAssociative(
                'SELECT i.direction, i.currency, SUM(i.subtotal) AS net, COUNT(*) AS invoices
                 FROM invoice i
                 WHERE i.company_id = :c AND i.direction IN (:d) AND ' . InsightsAggregator::eligibleSql() . $period . '
                 GROUP BY i.direction, i.currency',
                $params + $periodParams,
                $types,
            );

            return ['open' => $open, 'invoiced' => $invoiced];
        });

        $defaultCurrency = $company->getDefaultCurrency() ?? 'RON';
        $result = [
            'asOf' => $today->format('Y-m-d'),
            'period' => ['from' => $dateFrom, 'to' => $dateTo],
        ];
        foreach ($directions as $dir) {
            $pick = static fn (array $list): array => array_values(array_filter($list, static fn (array $r): bool => $r['direction'] === $dir));
            $result[$dir] = [
                'open' => self::byCurrency(array_map(static fn (array $r): array => [
                    'currency' => $r['currency'],
                    'amount' => self::decimal($r['amount']),
                    'invoiceCount' => (int) $r['invoices'],
                    'overdueAmount' => self::decimal($r['overdue_amount']),
                    'overdueCount' => (int) $r['overdue_invoices'],
                    'oldestOverdueDueDate' => $r['oldest_overdue'] ? substr((string) $r['oldest_overdue'], 0, 10) : null,
                ], $pick($rows['open'])), $defaultCurrency),
                'invoiced' => self::byCurrency(array_map(static fn (array $r): array => [
                    'currency' => $r['currency'],
                    'net' => self::decimal($r['net']),
                    'invoiceCount' => (int) $r['invoices'],
                ], $pick($rows['invoiced'])), $defaultCurrency),
            ];
        }

        return $result;
    }

    /**
     * How many invoices each quick filter would show, for the direction and period of the list and
     * every currency. Search and the other filters are left out on purpose: the counts describe the
     * period, not the current narrowing. `notSent` and `rejected` are absent for incoming invoices.
     *
     * @return array<string, int>
     */
    public function counts(Company $company, ?string $direction, ?string $dateFrom, ?string $dateTo, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $companyId = $company->getId()->toRfc4122();
        $key = sprintf('invoice_list_counts|%s|%s|%s|%s', $direction ?? '*', $dateFrom ?? '', $dateTo ?? '', $today->format('Y-m-d'));

        $row = $this->statsCache->get($companyId, $key, function () use ($companyId, $direction, $dateFrom, $dateTo, $today): array {
            [$period, $periodParams] = $this->periodSql($dateFrom, $dateTo);
            $params = ['c' => $companyId, 'today' => $today->format('Y-m-d')] + $periodParams;
            $where = 'i.company_id = :c AND i.deleted_at IS NULL' . $period;
            if ($direction !== null) {
                $where .= ' AND i.direction = :d';
                $params['d'] = $direction;
            }
            $open = self::openSql();

            return $this->conn->fetchAssociative(
                "SELECT COUNT(*) AS all_invoices,
                        COALESCE(SUM(i.status = 'draft'), 0) AS draft,
                        COALESCE(SUM($open), 0) AS open,
                        COALESCE(SUM($open AND i.amount_paid > 0), 0) AS partial,
                        COALESCE(SUM($open AND i.due_date < :today), 0) AS overdue,
                        COALESCE(SUM(" . self::notSentSql() . '), 0) AS not_sent,
                        COALESCE(SUM(' . self::rejectedSql() . "), 0) AS rejected
                 FROM invoice i WHERE $where",
                $params,
            ) ?: [];
        });

        $counts = [
            'all' => (int) ($row['all_invoices'] ?? 0),
            'draft' => (int) ($row['draft'] ?? 0),
            'open' => (int) ($row['open'] ?? 0),
            'partial' => (int) ($row['partial'] ?? 0),
            'overdue' => (int) ($row['overdue'] ?? 0),
        ];
        if ($direction !== 'incoming') {
            $counts['notSent'] = (int) ($row['not_sent'] ?? 0);
            $counts['rejected'] = (int) ($row['rejected'] ?? 0);
        }

        return $counts;
    }

    /**
     * The e-Factura state of each invoice on the page, read from fields already loaded.
     *
     * @param iterable<Invoice> $invoices
     *
     * @return array<string, string>|\stdClass invoice id to state
     */
    public function efacturaStates(iterable $invoices): array|\stdClass
    {
        $states = [];
        foreach ($invoices as $invoice) {
            $states[$invoice->getId()->toRfc4122()] = self::efacturaState($invoice);
        }

        return $states === [] ? new \stdClass() : $states;
    }

    /**
     * Where an invoice stands with e-Factura.
     *
     * Outgoing: draft, cancelled, not_sent, scheduled (waits for the automatic submission),
     * processing (uploaded, no answer yet), validated, rejected.
     * Incoming: received (downloaded from the SPV), imported (from a file), manual (typed in).
     * Nothing is owed to ANAF for an incoming invoice, so it never reads as not sent.
     * `not_sent` and `scheduled` together are exactly the invoices of the notSent count.
     */
    public static function efacturaState(Invoice $invoice): string
    {
        $status = $invoice->getStatus();
        if ($status === DocumentStatus::DRAFT) {
            return 'draft';
        }
        if ($status === DocumentStatus::CANCELLED) {
            return 'cancelled';
        }
        if ($invoice->getDirection() === InvoiceDirection::INCOMING) {
            if ($invoice->getAnafMessageId() !== null) {
                return 'received';
            }

            return $invoice->getImportJob() !== null ? 'imported' : 'manual';
        }

        $anaf = $invoice->getAnafStatus();

        return match (true) {
            $status === DocumentStatus::REJECTED => 'rejected',
            $status === DocumentStatus::SENT_TO_PROVIDER => 'processing',
            in_array($status, [DocumentStatus::VALIDATED, DocumentStatus::SYNCED], true), in_array($anaf, ['ok', 'validated'], true) => 'validated',
            $anaf === 'nok' => 'rejected',
            $invoice->getAnafUploadId() !== null => 'processing',
            in_array($status, [DocumentStatus::ISSUED, DocumentStatus::REFUND, DocumentStatus::REFUNDED], true) => $invoice->getScheduledSendAt() !== null ? 'scheduled' : 'not_sent',
            default => 'none',
        };
    }

    /** @return array{0: string, 1: array<string, string>} */
    private function periodSql(?string $dateFrom, ?string $dateTo): array
    {
        $sql = '';
        $params = [];
        if ($dateFrom !== null) {
            $sql .= ' AND i.issue_date >= :from';
            $params['from'] = $dateFrom;
        }
        if ($dateTo !== null) {
            $sql .= ' AND i.issue_date <= :to';
            $params['to'] = $dateTo;
        }

        return [$sql, $params];
    }

    /**
     * The company currency first, then the others by how many invoices they carry.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private static function byCurrency(array $rows, string $defaultCurrency): array
    {
        usort($rows, static fn (array $a, array $b): int => [$b['currency'] === $defaultCurrency, $b['invoiceCount']] <=> [$a['currency'] === $defaultCurrency, $a['invoiceCount']]);

        return $rows;
    }

    private static function decimal(mixed $value): string
    {
        return bcadd(is_numeric($value) ? (string) $value : '0', '0', 2);
    }
}
