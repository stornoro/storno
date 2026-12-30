<?php

namespace App\Service\Backup;

use App\Service\Cache\CompanyStatsCache;
use App\Service\CompanyDataPurger;
use App\Service\Insights\InsightsAggregator;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Writes a company backup back into a company, in one transaction: the optional purge, every
 * table, the references filled in afterwards and the files. Any failure rolls all of it back.
 *
 * Ids: a row keeps the id it had in the backup when that id is free, so restoring a company's
 * own backup brings back the same records and what points at them from outside the backup
 * (receipts, case files, e-invoice submissions) still finds them. An id taken by another
 * company's row is replaced by one derived from the target company, the table and the backup
 * id, so restoring the same archive into the same company again finds the rows it wrote.
 *
 * Without the purge, a row that is already in the company is kept as it is instead of being
 * written twice: matched by id, or by the unique keys of the schema (a series by its prefix, an
 * invoice by its idempotency key or ANAF message id). The children of a kept row (lines,
 * payments, events) are not written either, so a restore never adds a second set to a record.
 */
class CompanyRestoreService
{
    /**
     * Columns that hold an id of a backed-up table without a foreign key in the schema.
     * table => [column => referenced table]
     */
    private const LOGICAL_REFERENCES = [
        'recurring_invoice' => ['last_invoice_id' => 'invoice'],
    ];

    /**
     * User columns, cleared on restore: users are not part of the backup. Every foreign key to
     * `user` is cleared too; this list covers columns that have none.
     */
    private const USER_FK_COLUMNS = [
        'created_by_id',
        'updated_by_id',
        'deleted_by_id',
        'initiated_by_id',
        'sent_by_id',
        'user_id',
    ];

    /**
     * Columns that hold a storage key. A backup is user-uploaded, so a key taken from it could
     * name another company's file in the shared bucket. They are always cleared on insert and
     * only restoreFiles() fills them, with keys it builds under the target company.
     */
    private const STORAGE_PATH_COLUMNS = [
        'xml_path',
        'pdf_path',
        'signature_path',
        'storage_path',
        'etransport_xml_path',
    ];

    /**
     * Derived columns, cleared so the insights rebuild computes them for the target company.
     * table => [column, ...]
     */
    private const DERIVED_COLUMNS = [
        'invoice_line' => ['item_hash'],
    ];

    private const CHUNK = 1000;

    /** @var array<string, array<string, true>> table => [column => true] */
    private array $tableColumnCache = [];

    public function __construct(
        private readonly FilesystemOperator $defaultStorage,
        private readonly LoggerInterface $logger,
        private readonly CompanyStatsCache $statsCache,
        private readonly CompanyDataPurger $purger,
        private readonly InsightsAggregator $insights,
    ) {}

    /**
     * Restore company data from a backup ZIP.
     *
     * @param callable|null           $progressCallback fn(int $percent, string $step)
     * @param bool                    $purgeExisting    delete the company's rows of the backed-up tables first, in the same transaction
     * @param FilesystemOperator|null $storage          where the restored files go, the default storage when null. The queue
     *                                                  worker has no organization in context, so it passes the organization's.
     *
     * @return array<string, int> rows written per table
     */
    public function restore(
        Connection $conn,
        string $targetCompanyId,
        string $zipContent,
        bool $includeFiles = true,
        ?callable $progressCallback = null,
        bool $purgeExisting = false,
        ?FilesystemOperator $storage = null,
    ): array {
        $tmpFile = tempnam(sys_get_temp_dir(), 'restore_') . '.zip';
        file_put_contents($tmpFile, $zipContent);

        $zip = new \ZipArchive();
        if ($zip->open($tmpFile) !== true) {
            unlink($tmpFile);
            throw new \RuntimeException('Failed to open backup ZIP');
        }

        // Validate manifest
        $manifestJson = $zip->getFromName('manifest.json');
        if (!$manifestJson) {
            $zip->close();
            unlink($tmpFile);
            throw new \RuntimeException('Invalid backup: manifest.json not found');
        }

        $manifest = BackupManifest::fromJson($manifestJson);
        if (!$manifest->isCompatible()) {
            $zip->close();
            unlink($tmpFile);
            throw new \RuntimeException(sprintf('Incompatible backup version: %s', $manifest->version));
        }

        $state = new RestoreState($targetCompanyId, ForeignKeyMap::load($conn));
        $entityCounts = [];

        $withFiles = $includeFiles && $manifest->includesFiles;
        $totalSteps = count(BackupScope::restoreOrder()) + 1 + ($withFiles ? 1 : 0) + ($purgeExisting ? 1 : 0);
        $currentStep = 0;

        $conn->beginTransaction();

        try {
            $detached = null;
            if ($purgeExisting) {
                $this->reportProgress($progressCallback, $currentStep, $totalSteps, 'Purging existing data');
                $detached = $this->purger->purgeBackupScope($conn, $targetCompanyId, $state->keys);
                $currentStep++;
            }

            foreach (BackupScope::restoreOrder() as $table) {
                $this->reportProgress($progressCallback, $currentStep, $totalSteps, "Restoring {$table}");

                $entityCounts[$table] = $this->restoreTable($conn, $state, $table, $this->readTable($zip, $manifest, $table));
                $state->done[$table] = true;
                $currentStep++;
            }

            $this->reportProgress($progressCallback, $currentStep, $totalSteps, 'Fixing references');
            $this->applyDeferred($conn, $state);
            if ($detached !== null) {
                $this->reattach($conn, $state, $detached);
            }
            $currentStep++;

            if ($withFiles) {
                $this->reportProgress($progressCallback, $currentStep, $totalSteps, 'Restoring files');
                $this->restoreFiles($conn, $zip, $state->map, $targetCompanyId, $state->inserted, $storage ?? $this->defaultStorage);
                $currentStep++;
            }

            $conn->commit();
        } catch (\Throwable $e) {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            throw $e;
        } finally {
            $zip->close();
            unlink($tmpFile);
        }

        // The rows were written with plain SQL, which the ORM listeners do not see.
        $this->statsCache->invalidate($targetCompanyId);
        $this->reportProgress($progressCallback, $totalSteps - 1, $totalSteps, 'Rebuilding summaries');
        try {
            $this->insights->rebuildCompany($targetCompanyId);
        } catch (\Throwable $e) {
            // The data is in; the summaries catch up on the next rebuild.
            $this->logger->warning('Restore: insights rebuild failed', ['companyId' => $targetCompanyId, 'error' => $e->getMessage()]);
        }

        $this->logger->info('Restore: done', [
            'companyId' => $targetCompanyId,
            'written' => $entityCounts,
            'kept' => array_map('count', $state->reused),
            'skipped' => $state->skipped,
        ]);
        $this->reportProgress($progressCallback, $totalSteps, $totalSteps, 'Complete');

        return $entityCounts;
    }

    /**
     * Rows of one table from the archive. A table the archive leaves out is empty only when the
     * manifest counts no rows for it; an entry that is there but does not decode is an error. Both
     * errors stop the restore, which rolls back the purge with it.
     *
     * @return array<mixed>
     */
    private function readTable(\ZipArchive $zip, BackupManifest $manifest, string $table): array
    {
        $json = $zip->getFromName("data/{$table}.json");
        if ($json === false) {
            if ((int) ($manifest->entityCounts[$table] ?? 0) > 0) {
                throw new \RuntimeException(sprintf('Invalid backup: data/%s.json is missing but the manifest counts %d rows', $table, (int) $manifest->entityCounts[$table]));
            }

            return [];
        }

        $rows = json_decode($json, true);
        if (!is_array($rows)) {
            throw new \RuntimeException(sprintf('Invalid backup: data/%s.json is not a JSON list of rows', $table));
        }

        return $rows;
    }

    /**
     * The id a backup row gets when its own is taken by another company's row (or is not a
     * uuid): derived from the target company, the table and the backup id, so restoring the same
     * archive again finds the rows the first restore wrote instead of copying them twice.
     */
    private function replacementId(RestoreState $state, string $table, string $oldId): string
    {
        return Uuid::v5(Uuid::fromString($state->companyId), $table . ':' . $oldId)->toRfc4122();
    }

    /**
     * @param array<mixed> $rows rows of one table as the backup holds them
     *
     * @return int rows written
     */
    private function restoreTable(Connection $conn, RestoreState $state, string $table, array $rows): int
    {
        $rows = array_values(array_filter($rows, 'is_array'));
        if ($rows === []) {
            return 0;
        }

        $state->map[$table] ??= [];
        $state->reused[$table] ??= [];
        $state->inserted[$table] ??= [];

        $parent = BackupScope::parentOf($table);
        $owner = BackupScope::OWNED_BY[$table] ?? null;
        $hasCompany = $state->keys->hasCompanyId($table);
        $existing = $this->existingIds($conn, $state, $table, $rows, $hasCompany);
        $natural = new NaturalKeys($conn, $table, $state->companyId, $rows);
        $keys = $state->keys->from($table);
        $this->prefetchOutside($conn, $state, $table, $keys, $rows);
        $references = [];
        foreach ($keys as $key) {
            $references[$key['column']] = [$key['refTable'], $key['nullable']];
        }
        foreach (self::LOGICAL_REFERENCES[$table] ?? [] as $column => $refTable) {
            $references[$column] ??= [$refTable, true];
        }

        $written = 0;
        foreach ($rows as $row) {
            $oldId = isset($row['id']) && is_string($row['id']) ? $row['id'] : null;

            // A child follows its parent: no parent in this restore, or a parent kept as it was, means no row.
            $follows = $parent ?? $owner;
            if ($follows !== null) {
                [$column, $parentTable] = $follows;
                $oldParent = $row[$column] ?? null;
                $missing = !is_string($oldParent) || !isset($state->map[$parentTable][$oldParent]);
                if (($parent !== null && $missing) || (is_string($oldParent) && isset($state->reused[$parentTable][$oldParent]))) {
                    $this->skip($state, $table, $parent !== null && $missing ? 'parent not restored' : 'parent kept');
                    continue;
                }
            }

            // Already there under the same id, or under the id an earlier restore of this archive gave it?
            $newId = null;
            if ($oldId !== null) {
                // Ids compare case-insensitively in the schema; they are written in lower case.
                $candidates = Uuid::isValid($oldId) ? [strtolower($oldId)] : [];
                $candidates[] = $this->replacementId($state, $table, $oldId);
                foreach ($candidates as $candidate) {
                    if ($parent === null && $hasCompany && ($existing[$candidate] ?? null) === $state->companyId) {
                        $natural->keep($candidate, $row);
                        $this->keep($state, $table, $oldId, $candidate);
                        continue 2;
                    }
                }
                foreach ($candidates as $candidate) {
                    if (!array_key_exists($candidate, $existing)) {
                        $newId = $candidate;
                        break;
                    }
                }
            }

            // Already there under a unique key of the schema?
            $match = $natural->match($row);
            if ($match === NaturalKeys::SKIP) {
                $this->skip($state, $table, 'unique key taken');
                continue;
            }
            if ($match !== null) {
                $natural->keep($match, $row);
                if ($oldId !== null) {
                    $this->keep($state, $table, $oldId, $match);
                }
                continue;
            }
            $row = $natural->clearConflicts($row);

            $newId ??= (string) Uuid::v7();
            if ($oldId !== null) {
                $state->map[$table][$oldId] = $newId;
            }
            $row['id'] = $newId;

            $row = $this->remapRow($state, $table, $newId, $row, $references);
            if ($row === null) {
                unset($state->map[$table][(string) $oldId]);
                $this->skip($state, $table, 'required reference not restored');
                continue;
            }

            $this->insertRow($conn, $table, $row);
            $natural->added($newId, $row);
            $state->inserted[$table][$newId] = true;
            $written++;
        }

        return $written;
    }

    /**
     * Points every reference of a row at the target company's rows. Returns null when a NOT NULL
     * reference cannot be resolved, so the row is skipped instead of failing the restore.
     *
     * @param array<string, mixed>                       $row
     * @param array<string, array{0: string, 1: bool}> $references column => [referenced table, nullable]
     *
     * @return array<string, mixed>|null
     */
    private function remapRow(RestoreState $state, string $table, string $newId, array $row, array $references): ?array
    {
        if (array_key_exists('company_id', $row) || $state->keys->hasCompanyId($table)) {
            $row['company_id'] = $state->companyId;
        }

        foreach ($references as $column => [$refTable, $nullable]) {
            if ($column === 'company_id' || !array_key_exists($column, $row) || $row[$column] === null) {
                continue;
            }
            $value = (string) $row[$column];

            if ($refTable === 'user') {
                $row[$column] = null;
            } elseif (BackupScope::contains($refTable)) {
                if ($refTable === $table || !isset($state->done[$refTable])) {
                    // The referenced row may not be in yet: filled in once every table is.
                    if (!$nullable) {
                        throw new \LogicException(sprintf('Restore order: %s.%s needs %s before it', $table, $column, $refTable));
                    }
                    $state->deferred[] = [$table, $newId, $column, $refTable, $value];
                    $row[$column] = null;
                } else {
                    $row[$column] = $state->map[$refTable][$value] ?? null;
                }
            } else {
                // A table outside the backup: keep the reference only to a row the target company owns.
                $row[$column] = isset($state->outside[$refTable][$value]) ? $value : null;
            }

            if ($row[$column] === null && !$nullable) {
                return null;
            }
        }

        foreach (self::USER_FK_COLUMNS as $column) {
            if (array_key_exists($column, $row)) {
                $row[$column] = null;
            }
        }

        // Never trust storage keys from the archive
        foreach (self::STORAGE_PATH_COLUMNS as $column) {
            if (array_key_exists($column, $row)) {
                $row[$column] = null;
            }
        }

        foreach (self::DERIVED_COLUMNS[$table] ?? [] as $column) {
            if (array_key_exists($column, $row)) {
                $row[$column] = null;
            }
        }

        // Decode base64 content for attachments
        if ($table === 'invoice_attachment' && isset($row['content_base64'])) {
            $row['content'] = base64_decode((string) $row['content_base64']);
            unset($row['content_base64']);
        }

        return $row;
    }

    /**
     * Which of the backup's ids, and of their replacement ids, are already taken, and by which company.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, string> id => company id ('' for a table without one)
     */
    private function existingIds(Connection $conn, RestoreState $state, string $table, array $rows, bool $hasCompany): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if (!isset($row['id']) || !is_string($row['id'])) {
                continue;
            }
            if (Uuid::isValid($row['id'])) {
                $ids[] = strtolower($row['id']);
            }
            $ids[] = $this->replacementId($state, $table, $row['id']);
        }

        $existing = [];
        foreach (array_chunk(array_values(array_unique($ids)), self::CHUNK) as $chunk) {
            $found = $conn->fetchAllAssociative(
                sprintf('SELECT id, %s AS company FROM `%s` WHERE id IN (?)', $hasCompany ? 'company_id' : "''", $table),
                [$chunk],
                [ArrayParameterType::STRING],
            );
            foreach ($found as $row) {
                $existing[strtolower((string) $row['id'])] = (string) $row['company'];
            }
        }

        return $existing;
    }

    /**
     * Looks up, for references to tables outside the backup (product categories, receipts), which
     * values name a row the target company owns.
     *
     * @param list<array{table: string, column: string, refTable: string, nullable: bool}> $keys
     * @param list<array<string, mixed>>                                                    $rows
     */
    private function prefetchOutside(Connection $conn, RestoreState $state, string $table, array $keys, array $rows): void
    {
        foreach ($keys as $key) {
            $refTable = $key['refTable'];
            if (in_array($refTable, ['company', 'user'], true) || BackupScope::contains($refTable)) {
                continue;
            }
            $values = [];
            foreach ($rows as $row) {
                $value = $row[$key['column']] ?? null;
                if (is_string($value) && $value !== '' && !isset($state->outside[$refTable][$value])) {
                    $values[$value] = true;
                }
            }
            $state->outside[$refTable] ??= [];
            $ownedOnly = $state->keys->hasCompanyId($refTable);
            foreach (array_chunk(array_keys($values), self::CHUNK) as $chunk) {
                $found = $conn->fetchFirstColumn(
                    sprintf('SELECT id FROM `%s` WHERE id IN (?)%s', $refTable, $ownedOnly ? ' AND company_id = ?' : ''),
                    $ownedOnly ? [$chunk, $state->companyId] : [$chunk],
                    $ownedOnly ? [ArrayParameterType::STRING, \Doctrine\DBAL\ParameterType::STRING] : [ArrayParameterType::STRING],
                );
                foreach ($found as $id) {
                    $state->outside[$refTable][(string) $id] = true;
                }
            }
        }
    }

    /**
     * Fills the references that pointed at the same table or at a later one.
     */
    private function applyDeferred(Connection $conn, RestoreState $state): void
    {
        foreach ($state->deferred as [$table, $id, $column, $refTable, $oldRef]) {
            $newRef = $state->map[$refTable][$oldRef] ?? null;
            if ($newRef !== null) {
                $conn->executeStatement(sprintf('UPDATE `%s` SET `%s` = ? WHERE id = ?', $table, $column), [$newRef, $id]);
            }
        }
    }

    /**
     * Points the rows outside the backup that the purge detached at the restored rows, and writes
     * back the rows it had to delete. A reference to a row the backup does not hold stays NULL;
     * a deleted row whose NOT NULL reference has no restored row stays deleted.
     */
    private function reattach(Connection $conn, RestoreState $state, DetachedReferences $detached): void
    {
        $updates = [];
        foreach ($detached->nulled as $ref) {
            $newRef = $state->map[$ref['refTable']][$ref['ref']] ?? null;
            if ($newRef !== null) {
                $updates[$ref['table'] . '|' . $ref['column'] . '|' . $newRef][] = $ref['id'];
            }
        }
        foreach ($updates as $group => $ids) {
            [$table, $column, $newRef] = explode('|', $group, 3);
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                $conn->executeStatement(
                    sprintf('UPDATE `%s` SET `%s` = ? WHERE id IN (?)', $table, $column),
                    [$newRef, $chunk],
                    [\Doctrine\DBAL\ParameterType::STRING, ArrayParameterType::STRING],
                );
            }
        }

        $lost = 0;
        foreach ($detached->removed as ['table' => $table, 'row' => $row]) {
            foreach ($state->keys->from($table) as $key) {
                if (!BackupScope::contains($key['refTable']) || ($row[$key['column']] ?? null) === null) {
                    continue;
                }
                $row[$key['column']] = $state->map[$key['refTable']][(string) $row[$key['column']]] ?? null;
                if ($row[$key['column']] === null && !$key['nullable']) {
                    $row = null;
                    break;
                }
            }
            if ($row === null) {
                $lost++;
                continue;
            }
            $this->insertRow($conn, $table, $row, trusted: true);
        }

        $this->logger->info('Restore: outside references put back', [
            'companyId' => $state->companyId,
            'references' => count($detached->nulled),
            'rows' => count($detached->removed) - $lost,
            'rowsLost' => $lost,
        ]);
    }

    private function keep(RestoreState $state, string $table, string $oldId, string $existingId): void
    {
        $state->map[$table][$oldId] = $existingId;
        $state->reused[$table][$oldId] = true;
    }

    private function skip(RestoreState $state, string $table, string $reason): void
    {
        $state->skipped[$table][$reason] = ($state->skipped[$table][$reason] ?? 0) + 1;
    }

    /**
     * Column names of a table, looked up once per table from the live schema.
     *
     * @return array<string, true>
     */
    private function getTableColumns(Connection $conn, string $table): array
    {
        if (!isset($this->tableColumnCache[$table])) {
            $columns = [];
            foreach ($conn->createSchemaManager()->listTableColumns($table) as $column) {
                $columns[strtolower($column->getName())] = true;
            }
            $this->tableColumnCache[$table] = $columns;
        }

        return $this->tableColumnCache[$table];
    }

    /**
     * @param bool $trusted the row was read from this database (a detached row put back), not from the archive
     */
    private function insertRow(Connection $conn, string $table, array $row, bool $trusted = false): void
    {
        // Keys come from the (user-uploaded) backup JSON and end up as SQL
        // identifiers, so only accept well-formed names that exist on the table.
        $knownColumns = $this->getTableColumns($conn, $table);
        $filteredRow = [];
        foreach ($row as $column => $value) {
            if (!is_string($column) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $column)) {
                if (!$trusted) {
                    $this->logger->warning('Restore: dropping malformed column name', ['table' => $table, 'column' => (string) $column]);
                }
                continue;
            }
            if (!isset($knownColumns[$column])) {
                $this->logger->warning('Restore: dropping unknown column', ['table' => $table, 'column' => $column]);
                continue;
            }
            if (is_array($value)) {
                $value = json_encode($value, JSON_UNESCAPED_UNICODE);
            }
            $filteredRow[$column] = $value;
        }

        if ($filteredRow === []) {
            return;
        }

        $columns = array_keys($filteredRow);
        $placeholders = array_fill(0, count($columns), '?');

        $quotedColumns = array_map(fn (string $c) => $conn->quoteIdentifier($c), $columns);

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $conn->quoteIdentifier($table),
            implode(', ', $quotedColumns),
            implode(', ', $placeholders)
        );

        $conn->executeStatement($sql, array_values($filteredRow));
    }

    /**
     * @param array<string, array<string, string>> $uuidMap  table => [backup id => restored id]
     * @param array<string, array<string, true>>   $inserted table => [restored id => true], rows written by this restore
     */
    private function restoreFiles(Connection $conn, \ZipArchive $zip, array $uuidMap, string $targetCompanyId, array $inserted, FilesystemOperator $storage): void
    {
        // Restore invoice files and UPDATE database paths. A kept invoice keeps its own files.
        $invoiceMap = $uuidMap['invoice'] ?? [];
        foreach ($invoiceMap as $oldId => $newId) {
            if (!isset($inserted['invoice'][$newId])) {
                continue;
            }
            $fileMap = [
                'xml_path' => [
                    'zipPath' => "files/invoices/{$oldId}/invoice.xml",
                    'storagePath' => "invoices/{$targetCompanyId}/{$newId}.xml",
                ],
                'pdf_path' => [
                    'zipPath' => "files/invoices/{$oldId}/invoice.pdf",
                    'storagePath' => "invoices/{$targetCompanyId}/{$newId}.pdf",
                ],
                'signature_path' => [
                    'zipPath' => "files/invoices/{$oldId}/signature.p7s",
                    'storagePath' => "signatures/{$targetCompanyId}/{$newId}.p7s",
                ],
            ];

            $dbUpdates = [];

            foreach ($fileMap as $dbColumn => $paths) {
                $content = $zip->getFromName($paths['zipPath']);
                if ($content !== false) {
                    try {
                        $storage->write($paths['storagePath'], $content);
                        $dbUpdates[$dbColumn] = $paths['storagePath'];
                    } catch (\Throwable $e) {
                        $this->logger->warning('Failed to restore invoice file', [
                            'invoiceId' => $newId,
                            'zipPath' => $paths['zipPath'],
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }

            // Update the invoice row with new file paths
            if (!empty($dbUpdates)) {
                $setParts = [];
                $params = [];
                foreach ($dbUpdates as $col => $path) {
                    $setParts[] = "`{$col}` = ?";
                    $params[] = $path;
                }
                $params[] = $newId;
                $conn->executeStatement(
                    sprintf('UPDATE `invoice` SET %s WHERE id = ?', implode(', ', $setParts)),
                    $params
                );
            }
        }

        // Restore attachment files and UPDATE database paths
        $attachmentMap = $uuidMap['invoice_attachment'] ?? [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (str_starts_with($name, 'files/attachments/')) {
                $parts = explode('/', $name);
                if (count($parts) >= 4) {
                    $oldId = $parts[2];
                    // The entry name comes from the archive: keep the last segment only, so it
                    // cannot climb out of the attachment's folder.
                    $filename = basename(str_replace('\\', '/', implode('/', array_slice($parts, 3))));
                    $newId = $attachmentMap[$oldId] ?? null;
                    if ($newId && isset($inserted['invoice_attachment'][$newId]) && $filename !== '' && $filename !== '.' && $filename !== '..') {
                        $content = $zip->getFromName($name);
                        if ($content !== false) {
                            try {
                                $storagePath = "attachments/{$targetCompanyId}/{$newId}/{$filename}";
                                $storage->write($storagePath, $content);

                                // Update the attachment row with new storage path
                                $conn->executeStatement(
                                    'UPDATE `invoice_attachment` SET `storage_path` = ? WHERE id = ?',
                                    [$storagePath, $newId]
                                );
                            } catch (\Throwable $e) {
                                $this->logger->warning('Failed to restore attachment', [
                                    'attachmentId' => $newId,
                                    'zipPath' => $name,
                                    'error' => $e->getMessage(),
                                ]);
                            }
                        }
                    }
                }
            }
        }
    }

    private function reportProgress(?callable $callback, int $current, int $total, string $step): void
    {
        if ($callback) {
            $percent = $total > 0 ? (int) round(($current / $total) * 100) : 0;
            $callback($percent, $step);
        }
    }
}
