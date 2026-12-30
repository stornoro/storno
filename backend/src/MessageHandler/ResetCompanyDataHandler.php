<?php

namespace App\MessageHandler;

use App\Manager\CompanyManager;
use App\Manager\DocumentSeriesManager;
use App\Message\ResetCompanyDataMessage;
use App\Repository\CompanyRepository;
use App\Service\CompanyDataPurger;
use App\Service\CompanyFileCleaner;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler]
class ResetCompanyDataHandler
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CompanyRepository $companyRepository,
        private readonly CompanyDataPurger $purger,
        private readonly CompanyManager $companyManager,
        private readonly DocumentSeriesManager $documentSeriesManager,
        private readonly CompanyFileCleaner $fileCleaner,
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(ResetCompanyDataMessage $message): void
    {
        $company = $this->companyRepository->find(Uuid::fromString($message->companyId));
        if (!$company) {
            $this->logger->warning('ResetCompanyData: Company not found.', ['id' => $message->companyId]);
            return;
        }

        $files = $this->purger->deletionFiles($this->em->getConnection(), $message->companyId);

        // One transaction: a failure while recreating the defaults brings the purged data back.
        // Everything of the company goes (documents, SPV, declarations, cash register, webhooks,
        // Stripe links, e-invoice settings, case files, vehicles); the company row, member access
        // and email opt-outs stay.
        $this->em->wrapInTransaction(function () use ($company, $message): void {
            $this->purger->purgeForReset($this->em->getConnection(), $message->companyId);

            // Reset sync timestamp so next sync re-fetches everything
            $company->setLastSyncedAt(null);
            $company->setSyncEnabled(false);

            // Recreate default data (same as company creation)
            $this->documentSeriesManager->ensureDefaultSeries($company);
            $this->companyManager->ensureDefaultEmailTemplates($company);
            $this->companyManager->ensureDefaultVatRates($company);

            $this->em->flush();
        });

        // Files go only once the rows are gone for good: a rollback above keeps them.
        $removedFiles = $this->fileCleaner->delete($company, $files);

        $this->logger->info('ResetCompanyData: Reset completed.', ['companyId' => $message->companyId, 'filesRemoved' => $removedFiles]);
    }
}
