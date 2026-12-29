<?php

namespace App\Service\Backup;

/**
 * What a restore purge took away from rows outside the backup that pointed at rows it deleted,
 * so the restore can point them at the restored rows again.
 */
final class DetachedReferences
{
    /**
     * Nullable references that were set to NULL.
     *
     * @var list<array{table: string, column: string, id: string, refTable: string, ref: string}>
     */
    public array $nulled = [];

    /**
     * Rows deleted because a NOT NULL column pointed at a deleted row, as they were.
     *
     * @var list<array{table: string, row: array<string, mixed>}>
     */
    public array $removed = [];
}
