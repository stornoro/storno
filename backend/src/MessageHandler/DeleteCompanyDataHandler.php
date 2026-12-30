<?php

namespace App\MessageHandler;

use App\Entity\Company;
use App\Message\DeleteCompanyDataMessage;
use App\Repository\CompanyRepository;
use App\Service\CompanyDataPurger;
use App\Service\CompanyFileCleaner;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler]
class DeleteCompanyDataHandler
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CompanyRepository $companyRepository,
        private readonly CompanyDataPurger $purger,
        private readonly CompanyFileCleaner $fileCleaner,
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(DeleteCompanyDataMessage $message): void
    {
        // Disable soft-delete filter to access the soft-deleted company
        $filters = $this->em->getFilters();
        $filterWasEnabled = $filters->isEnabled('soft_delete');
        if ($filterWasEnabled) {
            $filters->disable('soft_delete');
        }

        try {
            $company = $this->companyRepository->find(Uuid::fromString($message->companyId));
            if (!$company) {
                $this->logger->warning('DeleteCompanyData: Company not found.', ['id' => $message->companyId]);
                return;
            }

            if (!$company->isDeleted()) {
                // Company was restored during grace period — skip hard delete
                $this->logger->info('DeleteCompanyData: Skipped — company was restored.', ['companyId' => $message->companyId]);
                return;
            }

            $conn = $this->em->getConnection();
            $files = $this->purger->deletionFiles($conn, $message->companyId);
            // The logo goes with the company row; a reset keeps both.
            $logo = (string) $company->getLogoPath();
            if ($logo !== '' && str_contains($logo, $message->companyId)) {
                $files[] = $logo;
            }

            // One transaction: when the company row cannot go, the purged data comes back.
            $conn->transactional(function (Connection $conn) use ($message): void {
                $this->purger->purgeForDeletion($conn, $message->companyId);

                // Finally delete the company itself
                $conn->executeStatement('DELETE FROM company WHERE id = ?', [$message->companyId]);
            });

            // Files go only once the rows are gone for good: a rollback above keeps them.
            $removedFiles = $this->fileCleaner->delete($company, $files);

            $this->logger->info('DeleteCompanyData: Deletion completed.', [
                'companyId' => $message->companyId,
                'files' => count($files),
                'filesRemoved' => $removedFiles,
            ]);
        } finally {
            if ($filterWasEnabled) {
                $filters->enable('soft_delete');
            }
        }
    }
}
