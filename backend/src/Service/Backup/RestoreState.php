<?php

namespace App\Service\Backup;

/**
 * What one restore has done so far, shared by the steps of CompanyRestoreService.
 */
final class RestoreState
{
    /** @var array<string, array<string, string>> table => [backup id => id in the target company] */
    public array $map = [];

    /** @var array<string, array<string, true>> table => [backup id => true], rows matched to an existing row and kept as they were */
    public array $reused = [];

    /** @var array<string, array<string, true>> table => [new id => true], rows this restore wrote */
    public array $inserted = [];

    /** @var array<string, true> tables already restored */
    public array $done = [];

    /** @var list<array{0: string, 1: string, 2: string, 3: string, 4: string}> [table, id, column, referenced table, backup id], filled in at the end */
    public array $deferred = [];

    /** @var array<string, array<string, true>> table outside the backup => [id the target company owns => true] */
    public array $outside = [];

    /** @var array<string, array<string, int>> table => [reason => rows skipped] */
    public array $skipped = [];

    public function __construct(
        public readonly string $companyId,
        public readonly ForeignKeyMap $keys,
    ) {
    }
}
