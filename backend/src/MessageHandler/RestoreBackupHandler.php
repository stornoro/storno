<?php

namespace App\MessageHandler;

use App\Enum\MessageKey;
use App\Message\RestoreBackupMessage;
use App\Repository\BackupJobRepository;
use App\Repository\CompanyRepository;
use App\Repository\UserRepository;
use App\Service\Backup\CompanyRestoreService;
use App\Service\Centrifugo\CentrifugoService;
use App\Service\NotificationService;
use App\Service\Storage\OrganizationStorageResolver;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class RestoreBackupHandler
{
    public function __construct(
        private readonly BackupJobRepository $backupJobRepository,
        private readonly CompanyRepository $companyRepository,
        private readonly UserRepository $userRepository,
        private readonly CompanyRestoreService $restoreService,
        private readonly FilesystemOperator $defaultStorage,
        private readonly OrganizationStorageResolver $storageResolver,
        private readonly NotificationService $notificationService,
        private readonly CentrifugoService $centrifugo,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(RestoreBackupMessage $message): void
    {
        $job = $this->backupJobRepository->find($message->backupJobId);
        if (!$job) {
            $this->logger->warning('BackupJob not found for restore', ['jobId' => $message->backupJobId]);
            return;
        }

        $company = $this->companyRepository->find($message->companyId);
        if (!$company) {
            $this->logger->warning('Company not found for restore', ['companyId' => $message->companyId]);
            return;
        }

        // The queue can hand the same message over twice (a worker that died mid-job, a redelivery).
        // Only a pending job starts; one that ran already keeps its outcome.
        if ($job->getStatus() !== 'pending') {
            $this->logger->warning('BackupJob already handled, message skipped', ['jobId' => $message->backupJobId, 'status' => $job->getStatus()]);
            return;
        }

        $user = $this->userRepository->find($message->userId);

        $job->setStatus('processing');
        $job->setCurrentStep('Starting restore');
        $this->entityManager->flush();

        $channel = 'backup:company_' . $message->companyId;

        try {
            $storagePath = $job->getStoragePath();
            $storage = $this->storageResolver->resolveForCompany($company);
            if (!$storagePath || !$storage->fileExists($storagePath)) {
                throw new \RuntimeException('Backup ZIP file not found in storage');
            }

            $zipContent = $storage->read($storagePath);
            $conn = $this->entityManager->getConnection();

            // The purge, when asked for, runs inside the restore's transaction: a failure at any
            // point leaves the company as it was.
            $entityCounts = $this->restoreService->restore(
                conn: $conn,
                targetCompanyId: $message->companyId,
                zipContent: $zipContent,
                progressCallback: function (int $percent, string $step) use ($job, $channel) {
                    $job->setProgress($percent);
                    $job->setCurrentStep($step);
                    $this->entityManager->flush();

                    $this->centrifugo->publish($channel, [
                        'event' => 'restore_progress',
                        'jobId' => (string) $job->getId(),
                        'progress' => $percent,
                        'step' => $step,
                    ]);
                },
                purgeExisting: $message->purgeExisting,
                storage: $storage,
            );

            $job->setStatus('completed');
            $job->setProgress(100);
            $job->setCurrentStep(null);
            $job->setMetadata($entityCounts);
            $job->setCompletedAt(new \DateTimeImmutable());
            $this->entityManager->flush();

            // Cleanup the uploaded ZIP
            try {
                $storage->delete($storagePath);
            } catch (\Throwable) {
                // Non-critical
            }

            $this->centrifugo->publish($channel, [
                'event' => 'restore_completed',
                'jobId' => (string) $job->getId(),
                'entityCounts' => $entityCounts,
            ]);

            if ($user) {
                $this->notificationService->createNotification(
                    $user,
                    'restore_completed',
                    'Restore completed',
                    sprintf('Company %s data has been restored successfully.', $company->getName()),
                    [
                        'entityCounts' => $entityCounts,
                        'titleKey' => MessageKey::TITLE_RESTORE_COMPLETED,
                        'messageKey' => MessageKey::MSG_RESTORE_COMPLETED,
                        'messageParams' => ['name' => $company->getName()],
                    ],
                );
                $this->entityManager->flush();
            }

            $this->logger->info('Backup restored', [
                'jobId' => (string) $job->getId(),
                'companyId' => $message->companyId,
                'entityCounts' => $entityCounts,
            ]);
        } catch (\Throwable $e) {
            $job->setStatus('failed');
            $job->setErrorMessage($e->getMessage());
            $job->setCompletedAt(new \DateTimeImmutable());
            $this->entityManager->flush();

            $this->centrifugo->publish($channel, [
                'event' => 'backup_error',
                'jobId' => (string) $job->getId(),
                'error' => $e->getMessage(),
            ]);

            $this->logger->error('Backup restore failed', [
                'jobId' => (string) $job->getId(),
                'companyId' => $message->companyId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
