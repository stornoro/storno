<?php

namespace App\Service\Declaration;

use App\Entity\Company;
use App\Entity\TaxDeclaration;
use App\Enum\DeclarationType;
use App\Repository\TaxDeclarationRepository;
use App\Service\Calendar\FiscalCalendarService;
use App\Service\Spv\SpvDocumentIngestionService;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Everything the declarations page shows at once: the obligations due soon, each matched with the
 * declarations stored in Storno for the same form and period; the filings ANAF rejected that no later
 * accepted filing has replaced; when Storno last read the SPV inbox; the counts behind the status
 * chips; and the declarations grouped by the month their reporting period ends, paged by period.
 *
 * Matching an obligation to declarations: same form, same kind of period (monthly, quarterly or
 * annual) and the same month, quarter or year. Every live declaration for that period counts,
 * corrections included, and the period takes the most advanced state among them: accepted, then
 * submitted or processing at ANAF, then not yet filed (draft, validated, queued or failed to send),
 * then rejected.
 */
final class DeclarationOverviewService
{
    public const STATE_MISSING = 'missing';
    public const STATE_DRAFT = 'draft';
    public const STATE_PROCESSING = 'processing';
    public const STATE_ACCEPTED = 'accepted';
    public const STATE_REJECTED = 'rejected';
    /** The obligation is not a form Storno holds (financial statements, the end of a contract). */
    public const STATE_UNTRACKED = 'untracked';

    /** Declaration statuses behind each state, which are also the status chips of the page. */
    public const STATE_STATUSES = [
        self::STATE_DRAFT => ['draft', 'validated', 'queued', 'error'],
        self::STATE_PROCESSING => ['submitted', 'processing'],
        self::STATE_REJECTED => ['rejected'],
        self::STATE_ACCEPTED => ['accepted'],
    ];

    /** Higher wins when several declarations cover the same period. */
    private const STATE_RANK = [
        self::STATE_REJECTED => 1,
        self::STATE_DRAFT => 2,
        self::STATE_PROCESSING => 3,
        self::STATE_ACCEPTED => 4,
    ];

    public function __construct(
        private readonly TaxDeclarationRepository $repository,
        private readonly FiscalCalendarService $calendar,
        private readonly NormalizerInterface $normalizer,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function overview(Company $company, \DateTimeImmutable $from, int $horizonDays, ?DeclarationType $type, ?int $year, ?string $state, int $page, int $limit): array
    {
        $rows = $this->repository->findReconciliationRows($company);
        $index = $this->index($company, $rows);

        return [
            'dueNext' => [
                'from' => $from->format('Y-m-d'),
                'days' => $horizonDays,
                'items' => $this->dueNext($company, $from, $horizonDays, $index),
            ],
            'rejected' => $this->rejected($company, $rows),
            'spv' => $company->getSpvDocumentsSyncedAt() !== null
                ? ['lastCheckedAt' => $company->getSpvDocumentsSyncedAt()->format(\DateTimeInterface::ATOM)]
                : null,
            'counts' => $this->counts($company, $type, $year),
        ] + $this->groups($company, $rows, $index, $type, $year, $state, $page, $limit);
    }

    /**
     * Calendar obligations due between `from` and `from + days`, plus the ones already past due that
     * still have nothing accepted or at ANAF. Each carries `state`, `declarationId` and
     * `declarationStatus` next to the calendar fields.
     *
     * @param array<string, list<array<string, mixed>>> $index
     * @return list<array<string, mixed>>
     */
    private function dueNext(Company $company, \DateTimeImmutable $from, int $days, array $index): array
    {
        $items = [];
        foreach ($this->calendar->upcoming($company, $from, $days) as $item) {
            $item += $this->reconcile($item, $index);
            $open = in_array($item['state'], [self::STATE_MISSING, self::STATE_DRAFT, self::STATE_REJECTED], true);
            if ($item['daysLeft'] < 0 && !$open) {
                continue;
            }
            $items[] = $item;
        }

        return $items;
    }

    /**
     * Rejected declarations that still need attention: no accepted declaration for the same form and
     * period was filed at the same time or later. `rejectedAt` is when Storno recorded the rejection
     * (the last change of the declaration); `followUp` is a newer declaration for the same period that
     * is not accepted yet, such as a correction in progress.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function rejected(Company $company, array $rows): array
    {
        $byPeriod = [];
        foreach ($rows as $row) {
            $byPeriod[$this->rowKey($company, $row)][] = $row;
        }

        $result = [];
        foreach ($rows as $row) {
            if ($row['status'] !== 'rejected') {
                continue;
            }
            $filedAt = $row['submitted_at'] ?? $row['created_at'];
            $resolved = false;
            $followUp = null;
            foreach ($byPeriod[$this->rowKey($company, $row)] as $other) {
                if ($other['id'] === $row['id']) {
                    continue;
                }
                if ($other['status'] === 'accepted' && ($other['submitted_at'] ?? $other['created_at']) >= $filedAt) {
                    $resolved = true;
                    break;
                }
                if ($other['status'] !== 'rejected' && $other['created_at'] > $row['created_at'] && $followUp === null) {
                    $followUp = ['id' => $other['id'], 'status' => $other['status']];
                }
            }
            if ($resolved) {
                continue;
            }
            $period = $this->periodOf($company, $row);
            $declarationType = DeclarationType::from($row['type']);
            $result[] = [
                'id' => $row['id'],
                'type' => $row['type'],
                'period' => $period,
                'rejectedAt' => $this->atom($row['updated_at'] ?? $row['created_at']),
                'dueDate' => $this->calendar->dueDateFor($declarationType, $period['kind'], $period['year'], $period['endMonth']),
                'followUp' => $followUp,
            ];
        }
        usort($result, static fn (array $a, array $b) => strcmp((string) $b['rejectedAt'], (string) $a['rejectedAt']));

        return $result;
    }

    /** @return array{all: int, draft: int, processing: int, rejected: int, accepted: int} */
    private function counts(Company $company, ?DeclarationType $type, ?int $year): array
    {
        $byStatus = $this->repository->countByStatus($company, $type, $year);
        $counts = ['all' => array_sum($byStatus)];
        foreach (self::STATE_STATUSES as $state => $statuses) {
            $counts[$state] = 0;
            foreach ($statuses as $status) {
                $counts[$state] += $byStatus[$status] ?? 0;
            }
        }

        return $counts;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, list<array<string, mixed>>> $index
     * @return array{groups: list<array<string, mixed>>, page: int, limit: int, totalPeriods: int}
     */
    private function groups(Company $company, array $rows, array $index, ?DeclarationType $type, ?int $year, ?string $state, int $page, int $limit): array
    {
        $statuses = $state !== null ? self::STATE_STATUSES[$state] : [];
        $keys = $this->repository->findPeriodKeys($company, $type, $year, $statuses, $page, $limit);
        $rowsById = [];
        foreach ($rows as $row) {
            $rowsById[$row['id']] = $row;
        }

        $groups = [];
        foreach ($keys['keys'] as $key) {
            $groups[$key] = ['year' => intdiv($key, 100), 'month' => $key % 100, 'expected' => null, 'items' => []];
        }
        foreach ($this->repository->findInPeriods($company, $type, $year, $statuses, $keys['keys']) as [$declaration, $key]) {
            $groups[$key]['items'][] = $this->listItem($company, $declaration, $rowsById[$declaration->getId()->toRfc4122()] ?? null);
        }
        foreach ($groups as $key => $group) {
            $groups[$key]['expected'] = $this->expected($company, $group['year'], $group['month'], $type, $index);
        }

        return [
            'groups' => array_values($groups),
            'page' => $page,
            'limit' => $limit,
            'totalPeriods' => $keys['total'],
        ];
    }

    /**
     * How many of the obligations the calendar expects for the period have a declaration in Storno.
     * Null when the calendar has no rule that applies (for the selected form, when there is one).
     *
     * @param array<string, list<array<string, mixed>>> $index
     * @return array{total: int, found: int, rejected: int, missing: list<string>}|null
     */
    private function expected(Company $company, int $year, int $month, ?DeclarationType $type, array $index): ?array
    {
        $items = $this->calendar->expectedForPeriodEnding($company, $year, $month);
        if ($type !== null) {
            $items = array_values(array_filter($items, static fn (array $i) => $i['declarationType'] === $type->value));
        }
        if ($items === []) {
            return null;
        }
        $result = ['total' => count($items), 'found' => 0, 'rejected' => 0, 'missing' => []];
        foreach ($items as $item) {
            $match = $this->reconcile($item, $index);
            if ($match['state'] === self::STATE_MISSING) {
                $result['missing'][] = $item['code'];
                continue;
            }
            $result['found']++;
            if ($match['state'] === self::STATE_REJECTED) {
                $result['rejected']++;
            }
        }

        return $result;
    }

    /**
     * The declaration as the list endpoint returns it, plus what the page shows per row.
     *
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>
     */
    private function listItem(Company $company, TaxDeclaration $declaration, ?array $row): array
    {
        $data = (array) $this->normalizer->normalize($declaration, null, ['groups' => ['declaration:list']]);
        $period = $row !== null ? $this->periodOf($company, $row) : $this->periodOf($company, [
            'type' => $declaration->getType()->value, 'period_type' => $declaration->getPeriodType(),
            'year' => $declaration->getYear(), 'month' => $declaration->getMonth(),
            'tip_decont' => null, 'tip_d394' => null, 'trimestru' => null,
        ]);
        $metadata = $declaration->getMetadata() ?? [];
        $filedAt = $declaration->getSubmittedAt()?->format(\DateTimeInterface::ATOM)
            ?? $this->anafDate($metadata['anafCreatedAt'] ?? null);

        return $data + [
            'period' => $period,
            'dueDate' => $this->calendar->dueDateFor($declaration->getType(), $period['kind'], $period['year'], $period['endMonth']),
            'filedAt' => $filedAt,
            'registrationNumber' => isset($metadata['registrationNumber']) && $metadata['registrationNumber'] !== '' ? (string) $metadata['registrationNumber'] : null,
            'uploadIndex' => $declaration->getAnafUploadId(),
            'hasRecipisa' => $declaration->getRecipisaPath() !== null,
            'rejectedAt' => $declaration->getStatus()->value === 'rejected' ? $declaration->getUpdatedAt()?->format(\DateTimeInterface::ATOM) : null,
        ];
    }

    /**
     * The match for a calendar obligation.
     *
     * @param array<string, mixed> $item
     * @param array<string, list<array<string, mixed>>> $index
     * @return array{state: string, declarationId: ?string, declarationStatus: ?string}
     */
    private function reconcile(array $item, array $index): array
    {
        if ($item['declarationType'] === null) {
            return ['state' => self::STATE_UNTRACKED, 'declarationId' => null, 'declarationStatus' => null];
        }
        $period = $item['period'];
        if (isset($item['dosarId'])) {
            // A dosar deadline is met only by a declaration of that dosar
            $candidates = $index['dosar:' . $item['dosarId'] . ':' . $item['declarationType']] ?? [];
        } else {
            $kind = isset($period['month']) ? 'monthly' : (isset($period['quarter']) ? 'quarterly' : 'annual');
            $candidates = $index[$this->key($item['declarationType'], $kind, (int) $period['year'], (int) ($period['month'] ?? $period['quarter'] ?? 0))] ?? [];
        }

        $best = null;
        $bestRank = 0;
        foreach ($candidates as $row) { // newest first, so the first of the best rank wins
            $rank = self::STATE_RANK[$this->stateOf($row['status'])];
            if ($rank > $bestRank) {
                $best = $row;
                $bestRank = $rank;
            }
        }
        if ($best === null) {
            return ['state' => self::STATE_MISSING, 'declarationId' => null, 'declarationStatus' => null];
        }

        return ['state' => $this->stateOf($best['status']), 'declarationId' => $best['id'], 'declarationStatus' => $best['status']];
    }

    /**
     * Declarations by form and period (and by dosar for the dosar deadlines), newest first.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, list<array<string, mixed>>>
     */
    private function index(Company $company, array $rows): array
    {
        $index = [];
        foreach ($rows as $row) {
            $index[$this->rowKey($company, $row)][] = $row;
            if ($row['dosar_id'] !== null) {
                $index['dosar:' . $row['dosar_id'] . ':' . $row['type']][] = $row;
            }
        }

        return $index;
    }

    /** @param array<string, mixed> $row */
    private function rowKey(Company $company, array $row): string
    {
        $period = $this->periodOf($company, $row);

        return $this->key($row['type'], $period['kind'], $period['year'], $period['month'] ?? $period['quarter'] ?? 0);
    }

    private function key(string $type, string $kind, int $year, int $number): string
    {
        return sprintf('%s:%s:%d:%d', $type, $kind, $year, $number);
    }

    /**
     * The reporting period of a stored declaration. The stored period type decides, except where it
     * is known to be unreliable: D398 is always quarterly; an uploaded XML says so in `tip_decont`,
     * `tip_D394` or `trimestru`; and a D100 for the last month of a quarter is quarterly when the
     * company pays income tax quarterly (the create form did not ask, the same rule the payment
     * reminders use).
     *
     * @param array<string, mixed> $row
     * @return array{kind: string, year: int, month?: int, quarter?: int, endMonth: int}
     */
    private function periodOf(Company $company, array $row): array
    {
        $year = (int) $row['year'];
        $month = max(1, min(12, (int) $row['month']));
        $kind = match (true) {
            $row['period_type'] === 'annual' => 'annual',
            $row['period_type'] === 'quarterly',
            $row['type'] === DeclarationType::D398->value,
            strtoupper((string) ($row['tip_decont'] ?? '')) === 'T',
            strtoupper((string) ($row['tip_d394'] ?? '')) === 'T',
            ($row['trimestru'] ?? null) !== null && $row['trimestru'] !== '',
            $row['type'] === DeclarationType::D100->value && $month % 3 === 0 && $company->getIncomeTaxPeriod() === Company::PERIOD_QUARTERLY => 'quarterly',
            default => 'monthly',
        };

        return match ($kind) {
            'annual' => ['kind' => 'annual', 'year' => $year, 'endMonth' => 12],
            'quarterly' => ['kind' => 'quarterly', 'year' => $year, 'quarter' => intdiv($month - 1, 3) + 1, 'endMonth' => (intdiv($month - 1, 3) + 1) * 3],
            default => ['kind' => 'monthly', 'year' => $year, 'month' => $month, 'endMonth' => $month],
        };
    }

    private function stateOf(string $status): string
    {
        foreach (self::STATE_STATUSES as $state => $statuses) {
            if (in_array($status, $statuses, true)) {
                return $state;
            }
        }

        return self::STATE_DRAFT;
    }

    private function atom(?string $dbDate): ?string
    {
        if ($dbDate === null || $dbDate === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($dbDate))->format(\DateTimeInterface::ATOM);
        } catch (\Exception) {
            return null;
        }
    }

    /** ANAF's `data_creare`, kept in the metadata of a declaration brought in from SPV. */
    private function anafDate(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }

        return SpvDocumentIngestionService::parseAnafDate($value)?->format(\DateTimeInterface::ATOM);
    }
}
