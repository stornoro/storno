<?php

declare(strict_types=1);

namespace App\Repository\Search;

use App\Repository\InvoiceRepository;
use App\Service\Cache\CompanyStatsCache;
use App\Util\SearchTerms;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\QueryBuilder;

/**
 * The search box of the invoice list, for companies large enough that scanning their invoices
 * with LIKE '%text%' takes seconds.
 *
 * A small company keeps the plain scan (SearchTerms over InvoiceRepository::searchColumns): it is
 * complete and fast at that size. From `$indexedFrom` invoices on, each typed word is resolved
 * through indexes instead:
 *
 *  1. the clients and suppliers the word matches (their tables are small), then their invoices;
 *  2. invoice numbers that start or end with the word ("FACT00" and "0042" find "FACT0042");
 *  3. tax ids on the invoice that start with the word.
 *
 * The word that matches the fewest invoices drives the query as a list of ids. A word that
 * matches more invoices than fit in such a list is applied as a condition instead; with that
 * many matches the newest twenty are found within the first rows of the date index.
 *
 * What the indexed path does not find: a word in the middle of an invoice number, and a name
 * on an invoice that has no linked client or supplier.
 */
final class InvoiceSearch
{
    /** More matching partners than this and the word is treated as a common one ("srl"). */
    private const PARTY_CAP = 300;
    /** Largest id list a single word may drive the query with. */
    private const ID_CAP = 2000;
    private const COUNT_TTL = 600;

    /** @var array<string, array<string, mixed>> resolutions of this request, one per company and text */
    private array $resolved = [];

    public function __construct(
        private readonly Connection $conn,
        private readonly CompanyStatsCache $statsCache,
        private readonly int $indexedFrom,
    ) {
    }

    /**
     * Narrows $qb to the invoices matching the text. The client must be left-joined as `c`.
     */
    public function apply(QueryBuilder $qb, string $alias, string $companyId, ?string $search): void
    {
        $patterns = SearchTerms::patterns($search);
        if ($patterns === []) {
            return;
        }
        if (!$this->isLarge($companyId)) {
            SearchTerms::applyTo($qb, $search, InvoiceRepository::searchColumns($alias));

            return;
        }

        $words = $this->resolve($companyId, $patterns);
        $driver = null;
        foreach ($words as $index => $word) {
            if ($word['ids'] !== null && ($driver === null || count($word['ids']) < count($words[$driver]['ids']))) {
                $driver = $index;
            }
        }

        foreach ($words as $index => $word) {
            $p = 'isearch' . $index;
            if ($index === $driver) {
                if ($word['ids'] === []) {
                    $qb->andWhere('1 = 0');

                    return;
                }
                $qb->andWhere("$alias.id IN (:{$p}ids)")->setParameter($p . 'ids', $word['ids'], ArrayParameterType::STRING);
                continue;
            }
            if ($word['broad']) {
                $columns = InvoiceRepository::searchColumns($alias);
                $qb->andWhere('(' . implode(' OR ', array_map(static fn (string $column): string => "$column LIKE :{$p}like", $columns)) . ')')
                    ->setParameter($p . 'like', $word['pattern']);
                continue;
            }

            // Too many matches for an id list. When they come from partners, only the partner
            // columns are compared: a single indexed condition counts and sums tens of thousands
            // of invoices quickly, an OR across five columns reads the whole company.
            $byPartner = $word['ids'] === null && ($word['clientIds'] !== [] || $word['supplierIds'] !== []);
            $or = [];
            if (!$byPartner) {
                $or = ["$alias.number LIKE :{$p}prefix", "$alias.numberReversed LIKE :{$p}suffix"];
                $qb->setParameter($p . 'prefix', $word['prefix'])->setParameter($p . 'suffix', $word['suffix']);
            }
            if ($word['clientIds'] !== []) {
                $or[] = "$alias.client IN (:{$p}clients)";
                $qb->setParameter($p . 'clients', $word['clientIds'], ArrayParameterType::STRING);
            }
            if ($word['supplierIds'] !== []) {
                $or[] = "$alias.supplier IN (:{$p}suppliers)";
                $qb->setParameter($p . 'suppliers', $word['supplierIds'], ArrayParameterType::STRING);
            }
            if ($word['taxId'] && !$byPartner) {
                $or[] = "$alias.senderCif LIKE :{$p}prefix";
                $or[] = "$alias.receiverCif LIKE :{$p}prefix";
            }
            $qb->andWhere('(' . implode(' OR ', $or) . ')');
        }
    }

    /**
     * Whether the text is so common in a large company that counting its matches means reading
     * every invoice ("srl"). The list then shows the newest matches and stops counting at a cap.
     */
    public function isUnbounded(string $companyId, ?string $search): bool
    {
        $patterns = SearchTerms::patterns($search);
        if ($patterns === [] || !$this->isLarge($companyId)) {
            return false;
        }
        foreach ($this->resolve($companyId, $patterns) as $word) {
            if (!$word['broad']) {
                return false;
            }
        }

        return true;
    }

    public function isLarge(string $companyId): bool
    {
        if ($this->indexedFrom <= 0) {
            return true;
        }
        $count = (int) $this->statsCache->get(
            $companyId,
            'invoice_search.count',
            fn (): int => (int) $this->conn->fetchOne('SELECT COUNT(*) FROM invoice WHERE company_id = :c', ['c' => $companyId]),
            self::COUNT_TTL,
        );

        return $count >= $this->indexedFrom;
    }

    /**
     * @param list<string> $patterns LIKE patterns from SearchTerms, one per word
     *
     * @return list<array{pattern: string, prefix: string, suffix: string, taxId: bool, clientIds: list<string>, supplierIds: list<string>, broad: bool, ids: ?list<string>}>
     */
    private function resolve(string $companyId, array $patterns): array
    {
        $cacheKey = $companyId . '|' . implode('|', $patterns);
        if (isset($this->resolved[$cacheKey])) {
            return $this->resolved[$cacheKey]['words'];
        }

        $words = [];
        foreach ($patterns as $pattern) {
            $prefix = substr($pattern, 1);
            $word = stripcslashes(substr($pattern, 1, -1));
            // The word backwards, escaped again, to match the start of the reversed number.
            $suffix = addcslashes(implode('', array_reverse(mb_str_split($word))), '\\%_') . '%';
            $taxId = ctype_digit($word);

            $clientIds = $this->conn->fetchFirstColumn(
                'SELECT id FROM client WHERE company_id = :c AND (name LIKE :p OR cui LIKE :p OR cnp LIKE :p OR vat_code LIKE :p) LIMIT ' . (self::PARTY_CAP + 1),
                ['c' => $companyId, 'p' => $pattern],
            );
            $supplierIds = $this->conn->fetchFirstColumn(
                'SELECT id FROM supplier WHERE company_id = :c AND (name LIKE :p OR cif LIKE :p OR vat_code LIKE :p) LIMIT ' . (self::PARTY_CAP + 1),
                ['c' => $companyId, 'p' => $pattern],
            );
            $broad = count($clientIds) > self::PARTY_CAP || count($supplierIds) > self::PARTY_CAP;

            $words[] = [
                'pattern' => $pattern,
                'prefix' => $prefix,
                'suffix' => $suffix,
                'taxId' => $taxId,
                'clientIds' => $broad ? [] : $clientIds,
                'supplierIds' => $broad ? [] : $supplierIds,
                'broad' => $broad,
                'ids' => $broad ? null : $this->ids($companyId, $prefix, $suffix, $taxId, $clientIds, $supplierIds),
            ];
        }

        return ($this->resolved[$cacheKey] = ['words' => $words])['words'];
    }

    /**
     * Ids of the invoices one word matches, each branch on its own index, or null when there are
     * more than fit in a list.
     *
     * @param list<string> $clientIds
     * @param list<string> $supplierIds
     *
     * @return list<string>|null
     */
    private function ids(string $companyId, string $prefix, string $suffix, bool $taxId, array $clientIds, array $supplierIds): ?array
    {
        $limit = self::ID_CAP + 1;
        $params = ['c' => $companyId, 'prefix' => $prefix, 'suffix' => $suffix];
        $types = [];
        $branches = [
            "(SELECT id FROM invoice WHERE company_id = :c AND number LIKE :prefix LIMIT $limit)",
            "(SELECT id FROM invoice WHERE company_id = :c AND number_reversed LIKE :suffix LIMIT $limit)",
        ];
        if ($clientIds !== []) {
            $branches[] = "(SELECT id FROM invoice WHERE company_id = :c AND client_id IN (:clients) LIMIT $limit)";
            $params['clients'] = $clientIds;
            $types['clients'] = ArrayParameterType::STRING;
        }
        if ($supplierIds !== []) {
            $branches[] = "(SELECT id FROM invoice WHERE company_id = :c AND supplier_id IN (:suppliers) LIMIT $limit)";
            $params['suppliers'] = $supplierIds;
            $types['suppliers'] = ArrayParameterType::STRING;
        }
        if ($taxId) {
            $branches[] = "(SELECT id FROM invoice WHERE company_id = :c AND sender_cif LIKE :prefix LIMIT $limit)";
            $branches[] = "(SELECT id FROM invoice WHERE company_id = :c AND receiver_cif LIKE :prefix LIMIT $limit)";
        }

        $ids = $this->conn->fetchFirstColumn(implode(' UNION ', $branches) . " LIMIT $limit", $params, $types);

        return count($ids) > self::ID_CAP ? null : array_map('strval', $ids);
    }
}
