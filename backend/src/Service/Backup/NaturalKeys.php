<?php

namespace App\Service\Backup;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The unique keys of the schema, other than the id, that a restored row could collide with:
 *
 *  - document_series (company_id, prefix): the existing series is kept and its number raised to
 *    the backup's when that is higher, so the next document never reuses a restored number;
 *  - invoice (company_id, idempotency_key) and anaf_message_id within the company: the existing
 *    invoice is kept;
 *  - invoice.anaf_message_id held by another company: the copy is written without it, the ANAF
 *    message stays with the company that has it;
 *  - invoice_share_token.token: a token already in use is not written again.
 *
 * The schema compares these case-insensitively and ignores trailing spaces, so the keys here do too.
 */
final class NaturalKeys
{
    /** match() result for a row that must not be written at all. */
    public const SKIP = "\0skip";

    private const CHUNK = 1000;

    /** @var array<string, string> key => id of the row that has it in the target company */
    private array $index = [];

    /** @var array<string, true> values taken outside the target company, or tokens taken anywhere */
    private array $taken = [];

    /** @var array<string, int> series id => current number */
    private array $seriesNumbers = [];

    /**
     * @param list<array<string, mixed>> $rows the backup's rows of $table
     */
    public function __construct(
        private readonly Connection $conn,
        private readonly string $table,
        private readonly string $companyId,
        array $rows,
    ) {
        match ($table) {
            'document_series' => $this->loadSeries(),
            'invoice' => $this->loadInvoices($rows),
            'invoice_share_token' => $this->loadTokens($rows),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return string|null id of the existing row to keep, self::SKIP, or null to write the row
     */
    public function match(array $row): ?string
    {
        foreach ($this->keysOf($row) as $key) {
            if (isset($this->index[$key])) {
                return $this->index[$key];
            }
        }
        if ($this->table === 'invoice_share_token' && isset($this->taken[self::norm($row['token'] ?? null)])) {
            return self::SKIP;
        }

        return null;
    }

    /**
     * The backup's row was matched to an existing one: bring over what must not go backwards.
     *
     * @param array<string, mixed> $row
     */
    public function keep(string $existingId, array $row): void
    {
        if ($this->table !== 'document_series') {
            return;
        }
        $number = (int) ($row['current_number'] ?? 0);
        if ($number > ($this->seriesNumbers[$existingId] ?? 0)) {
            $this->conn->executeStatement('UPDATE document_series SET current_number = ? WHERE id = ?', [$number, $existingId]);
            $this->seriesNumbers[$existingId] = $number;
        }
    }

    /**
     * Clears the values of a row about to be written that another company's row holds.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public function clearConflicts(array $row): array
    {
        if ($this->table === 'invoice' && isset($this->taken[self::norm($row['anaf_message_id'] ?? null)])) {
            $row['anaf_message_id'] = null;
        }

        return $row;
    }

    /**
     * Records the keys of a row just written, so a second row of the backup with the same key
     * is matched to it instead of failing on the index.
     *
     * @param array<string, mixed> $row
     */
    public function added(string $id, array $row): void
    {
        foreach ($this->keysOf($row) as $key) {
            $this->index[$key] = $id;
        }
        if ($this->table === 'document_series') {
            $this->seriesNumbers[$id] = (int) ($row['current_number'] ?? 0);
        }
        if ($this->table === 'invoice_share_token' && ($token = self::norm($row['token'] ?? null)) !== '') {
            $this->taken[$token] = true;
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return list<string>
     */
    private function keysOf(array $row): array
    {
        $keys = [];
        if ($this->table === 'document_series' && ($prefix = self::norm($row['prefix'] ?? null)) !== '') {
            $keys[] = 'prefix|' . $prefix;
        }
        if ($this->table === 'invoice') {
            if (($key = self::norm($row['idempotency_key'] ?? null)) !== '') {
                $keys[] = 'idempotency|' . $key;
            }
            if (($message = self::norm($row['anaf_message_id'] ?? null)) !== '') {
                $keys[] = 'anaf|' . $message;
            }
        }

        return $keys;
    }

    private function loadSeries(): void
    {
        foreach ($this->conn->fetchAllAssociative('SELECT id, prefix, current_number FROM document_series WHERE company_id = ?', [$this->companyId]) as $series) {
            $this->index['prefix|' . self::norm($series['prefix'])] = (string) $series['id'];
            $this->seriesNumbers[(string) $series['id']] = (int) $series['current_number'];
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function loadInvoices(array $rows): void
    {
        foreach ($this->chunks($rows, 'idempotency_key') as $chunk) {
            foreach ($this->conn->fetchAllAssociative(
                'SELECT id, idempotency_key FROM invoice WHERE company_id = ? AND idempotency_key IN (?)',
                [$this->companyId, $chunk],
                [\Doctrine\DBAL\ParameterType::STRING, ArrayParameterType::STRING],
            ) as $invoice) {
                $this->index['idempotency|' . self::norm($invoice['idempotency_key'])] = (string) $invoice['id'];
            }
        }

        foreach ($this->chunks($rows, 'anaf_message_id') as $chunk) {
            foreach ($this->conn->fetchAllAssociative(
                'SELECT id, company_id, anaf_message_id FROM invoice WHERE anaf_message_id IN (?)',
                [$chunk],
                [ArrayParameterType::STRING],
            ) as $invoice) {
                $message = self::norm($invoice['anaf_message_id']);
                if ((string) $invoice['company_id'] === $this->companyId) {
                    $this->index['anaf|' . $message] = (string) $invoice['id'];
                } else {
                    $this->taken[$message] = true;
                }
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function loadTokens(array $rows): void
    {
        foreach ($this->chunks($rows, 'token') as $chunk) {
            foreach ($this->conn->fetchFirstColumn('SELECT token FROM invoice_share_token WHERE token IN (?)', [$chunk], [ArrayParameterType::STRING]) as $token) {
                $this->taken[self::norm($token)] = true;
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<list<string>>
     */
    private function chunks(array $rows, string $column): array
    {
        $values = [];
        foreach ($rows as $row) {
            $value = $row[$column] ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                $values[(string) $value] = true;
            }
        }

        return array_chunk(array_map('strval', array_keys($values)), self::CHUNK);
    }

    private static function norm(mixed $value): string
    {
        return is_scalar($value) ? mb_strtolower(rtrim((string) $value)) : '';
    }
}
