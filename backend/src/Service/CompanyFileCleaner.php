<?php

namespace App\Service;

use App\Entity\Company;
use App\Service\Storage\OrganizationStorageResolver;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;

/**
 * Deletes a company's files after its rows are gone (hard delete, reset). Runs in the worker,
 * with no organization in context, so it tries the organization's own storage and then the
 * platform storage: a file written by a worker, or while the organization storage was down,
 * sits in the latter. A file that cannot be deleted is logged and skipped.
 */
class CompanyFileCleaner
{
    public function __construct(
        private readonly OrganizationStorageResolver $storageResolver,
        private readonly FilesystemOperator $platformStorage,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @param list<string> $paths
     *
     * @return int files removed
     */
    public function delete(Company $company, array $paths): int
    {
        if ($paths === []) {
            return 0;
        }

        $storages = [$this->platformStorage];
        try {
            $own = $this->storageResolver->resolveForCompany($company);
            if ($own !== $this->platformStorage) {
                array_unshift($storages, $own);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('CompanyFileCleaner: organization storage unavailable, files there stay.', ['companyId' => (string) $company->getId(), 'error' => $e->getMessage()]);
        }

        $removed = 0;
        foreach ($paths as $path) {
            foreach ($storages as $storage) {
                try {
                    if ($storage->fileExists($path)) {
                        $storage->delete($path);
                        ++$removed;
                    }
                } catch (\Throwable $e) {
                    $this->logger->warning('CompanyFileCleaner: could not delete a file.', ['path' => $path, 'error' => $e->getMessage()]);
                }
            }
        }

        return $removed;
    }
}
