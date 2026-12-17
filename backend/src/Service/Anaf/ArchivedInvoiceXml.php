<?php

declare(strict_types=1);

namespace App\Service\Anaf;

use App\Entity\Company;
use App\Service\Storage\OrganizationStorageResolver;
use League\Flysystem\FilesystemOperator;

/**
 * Reads the archived XML of an invoice: from the company's own storage first, then from the
 * platform one, where the scheduled sync writes.
 */
class ArchivedInvoiceXml
{
    public function __construct(
        private readonly OrganizationStorageResolver $storageResolver,
        private readonly FilesystemOperator $defaultStorage,
    ) {
    }

    public function read(?string $path, ?Company $company): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }
        $storages = [$this->defaultStorage];
        try {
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
