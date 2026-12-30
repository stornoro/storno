<?php

namespace App\Tests\Api;

/**
 * Tests for backup/restore API: /api/v1/backup
 *
 * Permission matrix:
 *   - admin@localhost.com   → ADMIN in org-1 → backup.manage ✓
 *   - contabil@localhost.com → ACCOUNTANT     → no backup.manage
 *   - angajat@localhost.com  → EMPLOYEE       → no backup.manage
 */
class BackupTest extends ApiTestCase
{
    // ─────────────────────────────────────────────────────────────────
    // POST /api/v1/backup — Create backup
    // ─────────────────────────────────────────────────────────────────

    public function testCreateBackupAsAdmin(): void
    {
        $this->login('admin@localhost.com');
        $companyId = $this->getFirstCompanyId();

        $data = $this->apiPost('/api/v1/backup', ['includeFiles' => false], ['X-Company' => $companyId]);

        $this->assertResponseStatusCodeSame(202);
        $this->assertArrayHasKey('job', $data);
        $this->assertEquals('backup', $data['job']['type']);
        // In test env, sync messenger processes immediately — status may already be completed
        $this->assertContains($data['job']['status'], ['pending', 'processing', 'completed']);
        $this->assertArrayHasKey('id', $data['job']);
    }

    public function testCreateBackupForbiddenForAccountant(): void
    {
        $this->login('contabil@localhost.com');
        $companyId = $this->getFirstCompanyId();

        $this->apiPost('/api/v1/backup', [], ['X-Company' => $companyId]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testCreateBackupForbiddenForEmployee(): void
    {
        $this->login('angajat@localhost.com');
        $companyId = $this->getFirstCompanyId();

        $this->apiPost('/api/v1/backup', [], ['X-Company' => $companyId]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testCreateBackupRequiresAuth(): void
    {
        $this->client->request('POST', '/api/v1/backup', [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], json_encode([]));

        $this->assertResponseStatusCodeSame(401);
    }

    // ─────────────────────────────────────────────────────────────────
    // GET /api/v1/backup/history — List backups
    // ─────────────────────────────────────────────────────────────────

    public function testListBackupHistory(): void
    {
        $this->login('admin@localhost.com');
        $companyId = $this->getFirstCompanyId();

        $data = $this->apiGet('/api/v1/backup/history', ['X-Company' => $companyId]);

        $this->assertResponseStatusCodeSame(200);
        $this->assertArrayHasKey('data', $data);
        $this->assertIsArray($data['data']);
    }

    public function testListBackupHistoryForbiddenForAccountant(): void
    {
        $this->login('contabil@localhost.com');
        $companyId = $this->getFirstCompanyId();

        $this->apiGet('/api/v1/backup/history', ['X-Company' => $companyId]);

        $this->assertResponseStatusCodeSame(403);
    }

    // ─────────────────────────────────────────────────────────────────
    // GET /api/v1/backup/{id}/status — Check backup status
    // ─────────────────────────────────────────────────────────────────

    public function testGetBackupStatus(): void
    {
        $this->login('admin@localhost.com');
        $companyId = $this->getFirstCompanyId();

        // Create a backup first
        $create = $this->apiPost('/api/v1/backup', ['includeFiles' => false], ['X-Company' => $companyId]);
        $this->assertResponseStatusCodeSame(202);
        $jobId = $create['job']['id'];

        // Check status
        $data = $this->apiGet("/api/v1/backup/{$jobId}/status", ['X-Company' => $companyId]);

        $this->assertResponseStatusCodeSame(200);
        $this->assertArrayHasKey('job', $data);
        $this->assertEquals($jobId, $data['job']['id']);
    }

    public function testGetBackupStatusNotFound(): void
    {
        $this->login('admin@localhost.com');
        $companyId = $this->getFirstCompanyId();

        $this->apiGet('/api/v1/backup/00000000-0000-0000-0000-000000000000/status', ['X-Company' => $companyId]);

        $this->assertResponseStatusCodeSame(404);
    }

    // ─────────────────────────────────────────────────────────────────
    // GET /api/v1/backup/{id}/download — Download not ready
    // ─────────────────────────────────────────────────────────────────

    public function testDownloadCompletedBackup(): void
    {
        $this->login('admin@localhost.com');
        $companyId = $this->getFirstCompanyId();

        // Create a backup (sync messenger completes it immediately)
        $create = $this->apiPost('/api/v1/backup', ['includeFiles' => false], ['X-Company' => $companyId]);
        $this->assertResponseStatusCodeSame(202);
        $jobId = $create['job']['id'];

        // In sync mode, the job should be completed
        if ($create['job']['status'] === 'completed') {
            // Download should work
            $this->client->request('GET', "/api/v1/backup/{$jobId}/download", [], [], $this->buildHeaders(['X-Company' => $companyId]));
            $this->assertResponseStatusCodeSame(200);
            $this->assertEquals('application/zip', $this->client->getResponse()->headers->get('Content-Type'));
        } else {
            // If still pending, download should fail
            $this->apiGet("/api/v1/backup/{$jobId}/download", ['X-Company' => $companyId]);
            $this->assertResponseStatusCodeSame(400);
        }
    }

    // ─────────────────────────────────────────────────────────────────
    // POST /api/v1/backup/restore — Restore requires file
    // ─────────────────────────────────────────────────────────────────

    public function testRestoreRequiresFile(): void
    {
        $this->login('admin@localhost.com');
        $companyId = $this->getFirstCompanyId();

        $data = $this->apiPost('/api/v1/backup/restore', [], ['X-Company' => $companyId]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertArrayHasKey('error', $data);
    }

    public function testRestoreForbiddenForAccountant(): void
    {
        $this->login('contabil@localhost.com');
        $companyId = $this->getFirstCompanyId();

        $this->apiPost('/api/v1/backup/restore', [], ['X-Company' => $companyId]);

        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * The restore endpoint stores the upload, queues the job and answers 202 with it. In prod the
     * message goes to the `async` worker; in the test env nothing is routed, so the bus runs
     * RestoreBackupHandler before the answer and the job is already done. The handler reads the
     * archive from the storage the controller wrote it to.
     */
    public function testRestoreAnswers202WithTheJobAndTheHandlerCompletesIt(): void
    {
        $this->login('admin@localhost.com');
        $companyId = $this->getFirstCompanyId();

        // A backup of the fixture company is larger than the 2 MB upload limit of the CLI, so the
        // upload is an archive that lists no rows: the restore runs every step and writes nothing.
        $tmp = tempnam(sys_get_temp_dir(), 'restore_test_');
        $archive = new \ZipArchive();
        $this->assertTrue($archive->open($tmp, \ZipArchive::OVERWRITE));
        $archive->addFromString('manifest.json', \App\Service\Backup\BackupManifest::create(
            companyName: 'Backup Test SRL',
            companyCui: '98000001',
            entityCounts: [],
            checksum: '',
            includesFiles: false,
        )->toJson());
        $archive->close();

        $headers = $this->buildHeaders(['X-Company' => $companyId]);
        unset($headers['CONTENT_TYPE']);
        $this->client->request(
            'POST',
            '/api/v1/backup/restore',
            ['purgeExisting' => 'false'],
            ['file' => new \Symfony\Component\HttpFoundation\File\UploadedFile($tmp, 'backup.zip', 'application/zip', null, true)],
            $headers,
        );
        @unlink($tmp);

        $this->assertResponseStatusCodeSame(202);
        $data = $this->decodeResponse();
        $this->assertSame('restore', $data['job']['type']);
        $this->assertSame('completed', $data['job']['status'], (string) ($data['job']['errorMessage'] ?? ''));

        $status = $this->apiGet("/api/v1/backup/restore/{$data['job']['id']}/status", ['X-Company' => $companyId]);
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('completed', $status['job']['status']);
        $this->assertSame(100, $status['job']['progress']);
    }

    /**
     * A job whose worker died stays "processing" forever unless something closes it. Reading
     * the company's jobs marks one with no change for longer than the limit as failed, and a new
     * job can start.
     */
    public function testResetIsRefusedWhileABackupRuns(): void
    {
        $this->login('admin@localhost.com');
        $companyId = $this->getFirstCompanyId();

        $conn = static::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->getConnection();
        $jobId = \Symfony\Component\Uid\Uuid::v7()->toRfc4122();
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $conn->insert('backup_job', ['id' => $jobId, 'company_id' => $companyId, 'type' => 'backup', 'status' => 'processing', 'progress' => 10, 'created_at' => $now, 'updated_at' => $now]);

        try {
            $this->apiPost("/api/v1/companies/{$companyId}/reset", [], ['X-Company' => $companyId]);
            $this->assertResponseStatusCodeSame(409);
        } finally {
            $conn->delete('backup_job', ['id' => $jobId]);
        }
    }

    public function testAJobStuckInTheWorkerIsShownAsFailedAndANewOneCanStart(): void
    {
        $this->login('admin@localhost.com');
        $companyId = $this->getFirstCompanyId();

        $conn = static::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->getConnection();
        $jobId = \Symfony\Component\Uid\Uuid::v7()->toRfc4122();
        $longAgo = (new \DateTimeImmutable(sprintf('-%d hours', \App\Repository\BackupJobRepository::STALE_AFTER_HOURS + 1)))->format('Y-m-d H:i:s');
        $conn->insert('backup_job', [
            'id' => $jobId,
            'company_id' => $companyId,
            'type' => 'restore',
            'status' => 'processing',
            'progress' => 40,
            'current_step' => 'Restoring invoice',
            'created_at' => $longAgo,
            'updated_at' => $longAgo,
        ]);

        $status = $this->apiGet("/api/v1/backup/restore/{$jobId}/status", ['X-Company' => $companyId]);
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('failed', $status['job']['status']);
        $this->assertSame(\App\Repository\BackupJobRepository::STALE_ERROR, $status['job']['errorMessage']);
        $this->assertNull($status['job']['currentStep']);

        $this->apiPost('/api/v1/backup', ['includeFiles' => false], ['X-Company' => $companyId]);
        $this->assertResponseStatusCodeSame(202);
    }

    /**
     * A recent job is not touched: the limit is what separates a slow job from a dead one.
     */
    public function testARecentRunningJobStaysRunningAndBlocksANewOne(): void
    {
        $this->login('admin@localhost.com');
        $companyId = $this->getFirstCompanyId();

        $conn = static::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->getConnection();
        $jobId = \Symfony\Component\Uid\Uuid::v7()->toRfc4122();
        $recent = (new \DateTimeImmutable('-10 minutes'))->format('Y-m-d H:i:s');
        $conn->insert('backup_job', [
            'id' => $jobId,
            'company_id' => $companyId,
            'type' => 'backup',
            'status' => 'processing',
            'progress' => 10,
            'created_at' => $recent,
            'updated_at' => $recent,
        ]);

        try {
            $status = $this->apiGet("/api/v1/backup/{$jobId}/status", ['X-Company' => $companyId]);
            $this->assertSame('processing', $status['job']['status']);

            $this->apiPost('/api/v1/backup', ['includeFiles' => false], ['X-Company' => $companyId]);
            $this->assertResponseStatusCodeSame(409);
        } finally {
            $conn->executeStatement('DELETE FROM backup_job WHERE id = ?', [$jobId]);
        }
    }

    // ─────────────────────────────────────────────────────────────────
    // Rate limiting: only 1 active job per company
    // ─────────────────────────────────────────────────────────────────

    /**
     * Rate limiting test: In test env with sync messenger, the first job
     * completes immediately, so we test the history endpoint to confirm
     * multiple jobs can't stack up. We verify by checking history grows.
     */
    public function testMultipleBackupsCreateHistory(): void
    {
        $this->login('admin@localhost.com');
        $companyId = $this->getFirstCompanyId();

        // Create first backup (sync messenger completes it immediately)
        $data1 = $this->apiPost('/api/v1/backup', ['includeFiles' => false], ['X-Company' => $companyId]);
        $this->assertResponseStatusCodeSame(202);
        $jobId1 = $data1['job']['id'];

        // Create second backup (first already completed in sync mode)
        $data2 = $this->apiPost('/api/v1/backup', ['includeFiles' => false], ['X-Company' => $companyId]);
        $this->assertResponseStatusCodeSame(202);
        $jobId2 = $data2['job']['id'];

        // Both should appear in history
        $history = $this->apiGet('/api/v1/backup/history', ['X-Company' => $companyId]);
        $this->assertResponseStatusCodeSame(200);
        $ids = array_column($history['data'], 'id');
        $this->assertContains($jobId1, $ids);
        $this->assertContains($jobId2, $ids);
    }
}
