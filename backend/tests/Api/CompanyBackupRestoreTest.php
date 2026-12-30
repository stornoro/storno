<?php

namespace App\Tests\Api;

use App\Entity\Company;
use App\Message\DeleteCompanyDataMessage;
use App\Message\ResetCompanyDataMessage;
use App\Message\RestoreBackupMessage;
use App\MessageHandler\DeleteCompanyDataHandler;
use App\MessageHandler\ResetCompanyDataHandler;
use App\MessageHandler\RestoreBackupHandler;
use App\Service\Backup\CompanyBackupService;
use App\Service\Backup\CompanyRestoreService;
use App\Service\Backup\ForeignKeyMap;
use App\Service\CompanyDataPurger;
use App\Service\Storage\OrganizationStorageResolver;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Backup and restore of one company against the test database, through the same handler the
 * queue runs. Each test builds its own company with invented data and removes it afterwards.
 *
 * The seeded company has rows the backup carries (series, partners, products, invoices with
 * lines and payments, a credit note, a proforma converted to an invoice, an import job) and rows
 * it does not carry but that point at them (an e-invoice submission, a case file, a receipt, a
 * product alias, a supplier product mapping, a trial balance, a product code claim).
 */
class CompanyBackupRestoreTest extends KernelTestCase
{
    private Connection $conn;
    private EntityManagerInterface $em;

    /** @var list<string> */
    private array $companies = [];

    /** @var array<string, string> name => id of the seeded rows */
    private array $ids = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->conn = $this->em->getConnection();
    }

    protected function tearDown(): void
    {
        foreach ($this->companies as $companyId) {
            $this->removeCompany($companyId);
        }
        $this->companies = [];
        parent::tearDown();
    }

    public function testRestoreWithPurgeBringsBackTheDataAndKeepsOutsideLinks(): void
    {
        $companyId = $this->seedCompany();
        $before = $this->counts($companyId);
        $zip = $this->backup($companyId);

        $job = $this->runRestore($companyId, $zip, purge: true);

        self::assertSame('completed', $job['status'], 'restore failed: ' . ($job['error_message'] ?? ''));
        self::assertSame($before, $this->counts($companyId));

        // Rows the backup carries came back under their own ids, so what points at them still does.
        self::assertSame($this->ids['invoice'], $this->conn->fetchOne('SELECT invoice_id FROM einvoice_submission WHERE id = ?', [$this->ids['submission']]));
        self::assertSame($this->ids['client'], $this->conn->fetchOne('SELECT client_id FROM dosar WHERE id = ?', [$this->ids['dosar']]));
        self::assertSame($this->ids['supplier'], $this->conn->fetchOne('SELECT supplier_id FROM dosar WHERE id = ?', [$this->ids['dosar']]));
        self::assertSame($this->ids['invoice'], $this->conn->fetchOne('SELECT converted_invoice_id FROM receipt WHERE id = ?', [$this->ids['receipt']]));
        self::assertSame($this->ids['product'], $this->conn->fetchOne('SELECT product_id FROM receipt_line WHERE id = ?', [$this->ids['receiptLine']]));
        self::assertSame($this->ids['product'], $this->conn->fetchOne('SELECT product_id FROM product_alias WHERE id = ?', [$this->ids['alias']]));
        self::assertSame($this->ids['product'], $this->conn->fetchOne('SELECT product_id FROM supplier_product_mapping WHERE id = ?', [$this->ids['mapping']]));

        // References between restored rows.
        self::assertSame($this->ids['invoice'], $this->conn->fetchOne('SELECT parent_document_id FROM invoice WHERE id = ?', [$this->ids['creditNote']]));
        self::assertSame($this->ids['invoice'], $this->conn->fetchOne('SELECT converted_invoice_id FROM proforma_invoice WHERE id = ?', [$this->ids['proforma']]));
        self::assertSame($this->ids['importJob'], $this->conn->fetchOne('SELECT import_job_id FROM client WHERE id = ?', [$this->ids['client']]));

        // Data the backup does not hold is left alone.
        self::assertSame(1, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM trial_balance WHERE company_id = ?', [$companyId]));
        self::assertSame(1, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM trial_balance_row WHERE trial_balance_id = ?', [$this->ids['trialBalance']]));
        self::assertSame(1, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM product_code_claim WHERE company_id = ?', [$companyId]));

        // Summary rows are rebuilt from the restored invoices: the stale month is gone, the real one is there.
        self::assertSame(0, (int) $this->conn->fetchOne("SELECT COUNT(*) FROM party_month_stats WHERE company_id = ? AND month = '2020-01-01'", [$companyId]));
        self::assertGreaterThan(0, (int) $this->conn->fetchOne("SELECT COUNT(*) FROM party_month_stats WHERE company_id = ? AND month = '2026-11-01'", [$companyId]));
    }

    public function testRestoreWithoutPurgeOnTheSameCompanyAddsNothingTwice(): void
    {
        $companyId = $this->seedCompany();
        $before = $this->counts($companyId);
        $zip = $this->backup($companyId);

        $job = $this->runRestore($companyId, $zip, purge: false);

        self::assertSame('completed', $job['status'], 'restore failed: ' . ($job['error_message'] ?? ''));
        self::assertSame($before, $this->counts($companyId));
    }

    public function testRestoreWithoutPurgeReusesASeriesWithTheSamePrefix(): void
    {
        $companyId = $this->seedCompany();
        $zip = $this->backup($companyId);

        // The series was deleted and created again since the backup: same prefix, new id, lower number.
        $newSeriesId = Uuid::v7()->toRfc4122();
        $this->conn->executeStatement('UPDATE invoice SET document_series_id = NULL WHERE company_id = ?', [$companyId]);
        $this->conn->executeStatement('UPDATE proforma_invoice SET document_series_id = NULL WHERE company_id = ?', [$companyId]);
        $this->conn->executeStatement('UPDATE receipt SET document_series_id = NULL WHERE company_id = ?', [$companyId]);
        $this->conn->executeStatement('DELETE FROM document_series WHERE company_id = ?', [$companyId]);
        $this->insert('document_series', ['id' => $newSeriesId, 'company_id' => $companyId, 'prefix' => 'BKT', 'current_number' => 1, 'type' => 'invoice', 'active' => 1]);

        $job = $this->runRestore($companyId, $zip, purge: false);

        self::assertSame('completed', $job['status'], 'restore failed: ' . ($job['error_message'] ?? ''));
        self::assertSame([$newSeriesId], $this->conn->fetchFirstColumn('SELECT id FROM document_series WHERE company_id = ?', [$companyId]));
        // The number never goes back: the restored invoices used numbers up to 2.
        self::assertSame(2, (int) $this->conn->fetchOne('SELECT current_number FROM document_series WHERE id = ?', [$newSeriesId]));
    }

    public function testRestoreIntoAnotherCompanyRemapsEveryReference(): void
    {
        $sourceId = $this->seedCompany();
        $sourceCounts = $this->counts($sourceId);
        $zip = $this->backup($sourceId);
        $targetId = $this->createCompany('Copie Test SRL');

        $job = $this->runRestore($targetId, $zip, purge: false);

        self::assertSame('completed', $job['status'], 'restore failed: ' . ($job['error_message'] ?? ''));
        self::assertSame($sourceCounts, $this->counts($sourceId), 'the source company must not change');
        self::assertSame(3, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM invoice WHERE company_id = ?', [$targetId]));

        // Every reference of a copied row points at a row of the target company.
        $foreign = $this->conn->fetchOne(
            'SELECT COUNT(*) FROM invoice i
             LEFT JOIN client c ON c.id = i.client_id
             LEFT JOIN supplier s ON s.id = i.supplier_id
             LEFT JOIN document_series ds ON ds.id = i.document_series_id
             LEFT JOIN import_job ij ON ij.id = i.import_job_id
             LEFT JOIN invoice p ON p.id = i.parent_document_id
             WHERE i.company_id = ?
               AND ((c.id IS NOT NULL AND c.company_id <> i.company_id)
                 OR (s.id IS NOT NULL AND s.company_id <> i.company_id)
                 OR (ds.id IS NOT NULL AND ds.company_id <> i.company_id)
                 OR (ij.id IS NOT NULL AND ij.company_id <> i.company_id)
                 OR (p.id IS NOT NULL AND p.company_id <> i.company_id))',
            [$targetId],
        );
        self::assertSame(0, (int) $foreign);
        self::assertSame(1, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM invoice WHERE company_id = ? AND parent_document_id IS NOT NULL', [$targetId]));
        self::assertSame(1, (int) $this->conn->fetchOne(
            'SELECT COUNT(*) FROM proforma_invoice pf JOIN invoice i ON i.id = pf.converted_invoice_id WHERE pf.company_id = ? AND i.company_id = ?',
            [$targetId, $targetId],
        ));
        self::assertSame(1, (int) $this->conn->fetchOne(
            'SELECT COUNT(*) FROM client c JOIN import_job ij ON ij.id = c.import_job_id WHERE c.company_id = ? AND ij.company_id = ?',
            [$targetId, $targetId],
        ));
        // The ANAF message id is unique across the platform and stays with the source company.
        self::assertSame(0, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM invoice WHERE company_id = ? AND anaf_message_id IS NOT NULL', [$targetId]));
    }

    public function testAFailedRestoreLeavesTheCompanyAsItWas(): void
    {
        $companyId = $this->seedCompany();
        $before = $this->counts($companyId);
        $zip = $this->backup($companyId);

        $service = self::getContainer()->get(CompanyRestoreService::class);
        $thrown = null;
        try {
            $service->restore(
                conn: $this->conn,
                targetCompanyId: $companyId,
                zipContent: $zip,
                includeFiles: false,
                progressCallback: static function (int $percent, string $step): void {
                    if (str_contains($step, 'invoice_line')) {
                        throw new \RuntimeException('simulated failure halfway through');
                    }
                },
                purgeExisting: true,
            );
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        self::assertNotNull($thrown, 'the restore should have failed');
        self::assertSame('simulated failure halfway through', $thrown->getMessage());

        self::assertFalse($this->conn->isTransactionActive());
        self::assertSame($before, $this->counts($companyId));
        self::assertSame($this->ids['invoice'], $this->conn->fetchOne('SELECT invoice_id FROM einvoice_submission WHERE id = ?', [$this->ids['submission']]));
        self::assertSame($this->ids['client'], $this->conn->fetchOne('SELECT client_id FROM dosar WHERE id = ?', [$this->ids['dosar']]));
    }

    public function testAnUnreadableTableRollsBackThePurge(): void
    {
        $companyId = $this->seedCompany();
        $before = $this->counts($companyId);
        $broken = $this->rewriteEntry($this->backup($companyId), 'data/invoice_line.json', 'not json');

        $thrown = null;
        try {
            $this->restoreDirectly($companyId, $broken);
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }

        self::assertNotNull($thrown, 'the restore should have failed');
        self::assertStringContainsString('invoice_line', $thrown->getMessage());

        self::assertSame($before, $this->counts($companyId));
    }

    public function testAMissingTableTheManifestCountsRollsBackThePurge(): void
    {
        $companyId = $this->seedCompany();
        $before = $this->counts($companyId);
        $broken = $this->rewriteEntry($this->backup($companyId), 'data/invoice_line.json', null);

        $thrown = null;
        try {
            $this->restoreDirectly($companyId, $broken);
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }

        self::assertNotNull($thrown, 'the restore should have failed');
        self::assertStringContainsString('invoice_line', $thrown->getMessage());

        self::assertSame($before, $this->counts($companyId));
    }

    public function testRestoreWithoutPurgeRaisesTheNumberOfASeriesKeptById(): void
    {
        $companyId = $this->seedCompany();
        $zip = $this->backup($companyId);
        $this->conn->executeStatement('UPDATE document_series SET current_number = 1 WHERE id = ?', [$this->ids['series']]);

        $job = $this->runRestore($companyId, $zip, purge: false);

        self::assertSame('completed', $job['status'], 'restore failed: ' . ($job['error_message'] ?? ''));
        self::assertSame(2, (int) $this->conn->fetchOne('SELECT current_number FROM document_series WHERE id = ?', [$this->ids['series']]));
    }

    public function testRestoringAnotherCompanysBackupTwiceAddsNothingTheSecondTime(): void
    {
        $sourceId = $this->seedCompany();
        $zip = $this->backup($sourceId);
        $targetId = $this->createCompany('Copie Test SRL');

        $first = $this->runRestore($targetId, $zip, purge: false);
        self::assertSame('completed', $first['status'], 'restore failed: ' . ($first['error_message'] ?? ''));
        $afterFirst = $this->counts($targetId);

        $second = $this->runRestore($targetId, $zip, purge: false);
        self::assertSame('completed', $second['status'], 'restore failed: ' . ($second['error_message'] ?? ''));
        self::assertSame($afterFirst, $this->counts($targetId));
    }

    public function testDeletingACompanyRollsBackThePurgeWhenTheCompanyRowCannotGo(): void
    {
        // Every row that points at the company is purged now, so a trigger stands in for whatever
        // could still stop the final DELETE. Nothing the purge deleted may stay deleted, and the
        // files stay too.
        $companyId = $this->seedCompany();
        $files = $this->seedCompanyBound($companyId);
        $before = $this->companyRows($companyId);
        $this->conn->executeStatement('UPDATE company SET deleted_at = NOW() WHERE id = ?', [$companyId]);
        $this->em->clear();

        $this->conn->executeStatement('DROP TRIGGER IF EXISTS test_block_company_delete');
        $this->conn->executeStatement(sprintf(
            "CREATE TRIGGER test_block_company_delete BEFORE DELETE ON company FOR EACH ROW
             BEGIN IF OLD.id = %s THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'company row blocked by the test'; END IF; END",
            $this->conn->quote($companyId),
        ));

        $thrown = null;
        try {
            self::getContainer()->get(DeleteCompanyDataHandler::class)(new DeleteCompanyDataMessage($companyId));
        } catch (\Doctrine\DBAL\Exception $e) {
            $thrown = $e;
        } finally {
            $this->conn->executeStatement('DROP TRIGGER IF EXISTS test_block_company_delete');
        }

        self::assertNotNull($thrown, 'the deletion should have failed');
        self::assertStringContainsString('company row blocked by the test', $thrown->getMessage());

        self::assertFalse($this->conn->isTransactionActive());
        self::assertSame($before, $this->companyRows($companyId));
        foreach ($files as $path) {
            self::assertTrue($this->storage($companyId)->fileExists($path), $path);
        }
    }

    public function testDeletingACompanyRemovesEveryRowThatPointsAtItAndItsFiles(): void
    {
        $companyId = $this->seedCompany();
        $files = $this->seedCompanyBound($companyId);
        $otherId = $this->seedCompany();
        $otherFiles = $this->seedCompanyBound($otherId);
        $otherBefore = $this->companyRows($otherId);
        self::assertSame([], array_keys($otherBefore, 0, true), 'every table that points at a company needs a seeded row');

        // A remote sign request belongs to its user: its key sets NULL, and the request stays.
        $userId = (string) $this->conn->fetchOne('SELECT id FROM `user` ORDER BY created_at LIMIT 1');
        $organizationId = (string) $this->conn->fetchOne('SELECT organization_id FROM company WHERE id = ?', [$companyId]);
        $agentId = $this->insert('remote_signing_agent', ['user_id' => $userId, 'organization_id' => $organizationId, 'name' => 'Agent test', 'platform' => 'macos', 'public_key' => bin2hex(random_bytes(16)), 'locked' => 0, 'token_present' => 0, 'certificates' => '[]', 'created_at' => '2026-11-10 10:00:00']);
        $signRequestId = $this->insert('remote_sign_request', ['agent_id' => $agentId, 'user_id' => $userId, 'company_id' => $companyId, 'certificate_id' => 'cert-1', 'visible' => 0, 'state' => 'done', 'created_at' => '2026-11-10 10:00:00', 'expires_at' => '2026-11-10 10:05:00']);

        $this->conn->executeStatement('UPDATE company SET deleted_at = NOW() WHERE id = ?', [$companyId]);
        $this->em->clear();

        try {
            self::getContainer()->get(DeleteCompanyDataHandler::class)(new DeleteCompanyDataMessage($companyId));
            self::assertSame([null], $this->conn->fetchFirstColumn('SELECT company_id FROM remote_sign_request WHERE id = ?', [$signRequestId]));
        } finally {
            $this->conn->executeStatement('DELETE FROM remote_sign_request WHERE id = ?', [$signRequestId]);
            $this->conn->executeStatement('DELETE FROM remote_signing_agent WHERE id = ?', [$agentId]);
        }

        self::assertFalse($this->conn->fetchOne('SELECT 1 FROM company WHERE id = ?', [$companyId]));
        self::assertSame([], array_filter($this->companyRows($companyId)));
        foreach ($files as $path) {
            self::assertFalse($this->storage($otherId)->fileExists($path), "$path should be deleted");
        }

        // The other company keeps every row and every file.
        self::assertSame($otherBefore, $this->companyRows($otherId));
        foreach ($otherFiles as $path) {
            self::assertTrue($this->storage($otherId)->fileExists($path), "$path should stay");
        }
    }

    public function testResettingACompanyEmptiesEveryTableButKeepsAccessAndOptOuts(): void
    {
        $companyId = $this->seedCompany();
        $files = $this->seedCompanyBound($companyId);
        $otherId = $this->seedCompany();
        $otherFiles = $this->seedCompanyBound($otherId);
        $otherBefore = $this->companyRows($otherId);
        $before = $this->companyRows($companyId);
        $this->em->clear();

        self::getContainer()->get(ResetCompanyDataHandler::class)(new ResetCompanyDataMessage($companyId));

        self::assertSame('1', (string) $this->conn->fetchOne('SELECT 1 FROM company WHERE id = ?', [$companyId]));
        // Recreated after the purge, like on a new company.
        $defaults = ['document_series', 'email_template', 'vat_rate'];
        foreach ($this->companyRows($companyId) as $key => $count) {
            $table = explode('.', $key)[0];
            if (\in_array($table, CompanyDataPurger::RESET_KEEPS, true)) {
                self::assertSame($before[$key], $count, "$key should stay");
            } elseif (!\in_array($table, $defaults, true)) {
                self::assertSame(0, $count, "$key should be empty");
            }
        }
        foreach ($files as $path) {
            self::assertFalse($this->storage($otherId)->fileExists($path), "$path should be deleted");
        }

        self::assertSame($otherBefore, $this->companyRows($otherId));
        foreach ($otherFiles as $path) {
            self::assertTrue($this->storage($otherId)->fileExists($path), "$path should stay");
        }
    }

    public function testTheRestoreHandlerSkipsAJobThatAlreadyRan(): void
    {
        // A message handed over a second time (a redelivery after a worker died) restores nothing.
        $companyId = $this->seedCompany();
        $zip = $this->backup($companyId);
        $before = $this->counts($companyId);

        $row = $this->runRestore($companyId, $zip, true, 'processing');

        self::assertSame('processing', $row['status']);
        self::assertSame(0, (int) $row['progress']);
        self::assertSame($before, $this->counts($companyId));
    }

    public function testFullPurgeDetachesRowsOutsideItsTables(): void
    {
        // The purge behind a company reset: everything goes, rows of other tables let go.
        $companyId = $this->seedCompany();

        $this->conn->transactional(fn () => self::getContainer()->get(CompanyDataPurger::class)->purge($this->conn, $companyId));

        foreach (['invoice', 'receipt', 'client', 'import_job', 'trial_balance', 'product_alias', 'supplier_product_mapping'] as $table) {
            self::assertSame(0, (int) $this->conn->fetchOne("SELECT COUNT(*) FROM `$table` WHERE company_id = ?", [$companyId]), $table);
        }
        self::assertFalse($this->conn->fetchOne('SELECT 1 FROM einvoice_submission WHERE id = ?', [$this->ids['submission']]));
        self::assertNull($this->conn->fetchOne('SELECT client_id FROM dosar WHERE id = ?', [$this->ids['dosar']]));
    }

    // ── Helpers ─────────────────────────────────────────────────────

    /**
     * @return array<string, int>
     */
    private function counts(string $companyId): array
    {
        $counts = [];
        foreach (['document_series', 'client', 'supplier', 'product', 'invoice', 'payment', 'proforma_invoice', 'import_job', 'receipt', 'dosar'] as $table) {
            $counts[$table] = (int) $this->conn->fetchOne("SELECT COUNT(*) FROM `$table` WHERE company_id = ?", [$companyId]);
        }
        $counts['invoice_line'] = (int) $this->conn->fetchOne('SELECT COUNT(*) FROM invoice_line l JOIN invoice i ON i.id = l.invoice_id WHERE i.company_id = ?', [$companyId]);
        $counts['einvoice_submission'] = (int) $this->conn->fetchOne('SELECT COUNT(*) FROM einvoice_submission s JOIN invoice i ON i.id = s.invoice_id WHERE i.company_id = ?', [$companyId]);
        $counts['product_alias'] = (int) $this->conn->fetchOne('SELECT COUNT(*) FROM product_alias WHERE company_id = ?', [$companyId]);
        $counts['supplier_product_mapping'] = (int) $this->conn->fetchOne('SELECT COUNT(*) FROM supplier_product_mapping WHERE company_id = ?', [$companyId]);

        return $counts;
    }

    private function backup(string $companyId): string
    {
        return self::getContainer()->get(CompanyBackupService::class)->generate($this->conn, $companyId, 'Backup Test SRL', '98000001', includeFiles: false);
    }

    /**
     * Stores the archive where the controller would, then runs the queue handler on it.
     *
     * @return array<string, mixed> the backup_job row afterwards
     */
    private function runRestore(string $companyId, string $zip, bool $purge, string $status = 'pending'): array
    {
        $jobId = Uuid::v7()->toRfc4122();
        $storagePath = sprintf('backups/%s/restore-%s.zip', $companyId, $jobId);
        $company = $this->em->find(Company::class, $companyId);
        self::getContainer()->get(OrganizationStorageResolver::class)->resolveForCompany($company)->write($storagePath, $zip);
        $this->insert('backup_job', ['id' => $jobId, 'company_id' => $companyId, 'type' => 'restore', 'status' => $status, 'progress' => 0, 'storage_path' => $storagePath]);

        $handler = self::getContainer()->get(RestoreBackupHandler::class);
        // No such user: the handler skips the notification.
        $handler(new RestoreBackupMessage($jobId, $companyId, Uuid::v7()->toRfc4122(), $purge));

        return $this->conn->fetchAssociative('SELECT * FROM backup_job WHERE id = ?', [$jobId]);
    }

    private function restoreDirectly(string $companyId, string $zip): void
    {
        self::getContainer()->get(CompanyRestoreService::class)->restore(
            conn: $this->conn,
            targetCompanyId: $companyId,
            zipContent: $zip,
            includeFiles: false,
            purgeExisting: true,
        );
    }

    /**
     * Returns the archive with one entry replaced, or removed when $content is null.
     */
    private function rewriteEntry(string $zip, string $name, ?string $content): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'backup_test_');
        file_put_contents($tmp, $zip);
        $archive = new \ZipArchive();
        self::assertTrue($archive->open($tmp));
        $archive->deleteName($name);
        if ($content !== null) {
            $archive->addFromString($name, $content);
        }
        $archive->close();
        $result = file_get_contents($tmp);
        unlink($tmp);

        return $result;
    }

    private function createCompany(string $name): string
    {
        $organizationId = $this->conn->fetchOne('SELECT organization_id FROM company ORDER BY created_at LIMIT 1');
        self::assertNotFalse($organizationId, 'fixtures must provide a company');

        $id = $this->insert('company', [
            'organization_id' => $organizationId,
            'name' => $name,
            'cif' => random_int(980000000, 989999999),
            'city' => 'Sector 1',
            'state' => 'B',
            'country' => 'RO',
            'default_currency' => 'RON',
            'sync_days_back' => 60,
        ]);
        $this->companies[] = $id;

        return $id;
    }

    private function seedCompany(): string
    {
        $companyId = $this->createCompany('Backup Test SRL');
        $c = ['company_id' => $companyId];

        $this->ids['importJob'] = $this->insert('import_job', $c + ['import_type' => 'clients', 'source' => 'generic', 'file_format' => 'csv', 'status' => 'completed']);
        $this->ids['series'] = $this->insert('document_series', $c + ['prefix' => 'BKT', 'current_number' => 2, 'type' => 'invoice', 'active' => 1]);
        $this->ids['client'] = $this->insert('client', $c + ['type' => 'company', 'name' => 'Client Exemplu SRL', 'country' => 'RO', 'source' => 'manual', 'import_job_id' => $this->ids['importJob']]);
        $this->ids['supplier'] = $this->insert('supplier', $c + ['name' => 'Furnizor Exemplu SRL', 'country' => 'RO', 'source' => 'manual']);
        $this->ids['product'] = $this->insert('product', $c + ['name' => 'Consultanta', 'unit_of_measure' => 'H87', 'default_price' => '100.00', 'currency' => 'RON', 'vat_rate' => '19.00', 'vat_category_code' => 'S', 'usage' => 'both', 'source' => 'manual', 'is_active' => 1]);

        $invoice = $c + ['document_type' => 'invoice', 'status' => 'issued', 'currency' => 'RON', 'issue_date' => '2026-11-10', 'language' => 'ro', 'subtotal' => '100.00', 'vat_total' => '19.00', 'total' => '119.00', 'discount' => '0.00'];
        $this->ids['invoice'] = $this->insert('invoice', $invoice + ['number' => 'BKT0001', 'direction' => 'outgoing', 'client_id' => $this->ids['client'], 'document_series_id' => $this->ids['series'], 'anaf_message_id' => (string) random_int(9000000000, 9999999999)]);
        $this->ids['creditNote'] = $this->insert('invoice', $invoice + ['number' => 'BKT0002', 'direction' => 'outgoing', 'document_type' => 'credit_note', 'total' => '-119.00', 'client_id' => $this->ids['client'], 'document_series_id' => $this->ids['series'], 'parent_document_id' => $this->ids['invoice']]);
        $this->ids['incoming'] = $this->insert('invoice', $invoice + ['number' => 'F-77', 'direction' => 'incoming', 'supplier_id' => $this->ids['supplier']]);

        $line = ['position' => 1, 'description' => 'Consultanta noiembrie', 'quantity' => '1.0000', 'unit_of_measure' => 'H87', 'unit_price' => '100.00', 'vat_rate' => '19.00', 'vat_category_code' => 'S', 'vat_amount' => '19.00', 'line_total' => '100.00', 'discount' => '0.00', 'discount_percent' => '0.00'];
        $this->insert('invoice_line', $line + ['invoice_id' => $this->ids['invoice'], 'product_id' => $this->ids['product']]);
        $this->insert('invoice_line', $line + ['invoice_id' => $this->ids['creditNote']]);
        $this->insert('invoice_line', $line + ['invoice_id' => $this->ids['incoming']]);
        $this->insert('payment', $c + ['invoice_id' => $this->ids['invoice'], 'amount' => '119.00', 'currency' => 'RON', 'payment_date' => '2026-11-20', 'payment_method' => 'bank_transfer']);

        $this->ids['proforma'] = $this->insert('proforma_invoice', $c + ['number' => 'PF-1', 'status' => 'converted', 'currency' => 'RON', 'issue_date' => '2026-11-01', 'subtotal' => '100.00', 'vat_total' => '19.00', 'total' => '119.00', 'discount' => '0.00', 'language' => 'ro', 'client_id' => $this->ids['client'], 'converted_invoice_id' => $this->ids['invoice']]);

        // Outside the backup, pointing into it.
        $this->ids['submission'] = $this->insert('einvoice_submission', ['invoice_id' => $this->ids['invoice'], 'provider' => 'anaf', 'status' => 'accepted', 'updated_at' => '2026-11-10 10:00:00']);
        $this->ids['dosar'] = $this->insert('dosar', $c + ['type' => 'contract', 'title' => 'Contract exemplu', 'subject' => '{}', 'status' => 'active', 'deadline_notified' => '[]', 'client_id' => $this->ids['client'], 'supplier_id' => $this->ids['supplier'], 'updated_at' => '2026-11-10 10:00:00']);
        $this->ids['receipt'] = $this->insert('receipt', $c + ['number' => 'BON-1', 'status' => 'invoiced', 'currency' => 'RON', 'issue_date' => '2026-11-05', 'subtotal' => '100.00', 'vat_total' => '19.00', 'total' => '119.00', 'discount' => '0.00', 'client_id' => $this->ids['client'], 'converted_invoice_id' => $this->ids['invoice'], 'document_series_id' => $this->ids['series']]);
        $this->ids['receiptLine'] = $this->insert('receipt_line', $line + ['receipt_id' => $this->ids['receipt'], 'product_id' => $this->ids['product']]);
        $this->ids['alias'] = $this->insert('product_alias', $c + ['product_id' => $this->ids['product'], 'name' => 'consultanta ore', 'unit_of_measure' => 'H87', 'origin' => 'import', 'locked' => 0]);
        $this->ids['mapping'] = $this->insert('supplier_product_mapping', $c + ['supplier_id' => $this->ids['supplier'], 'product_id' => $this->ids['product'], 'hits' => 1, 'confirmed' => 0]);
        $this->ids['trialBalance'] = $this->insert('trial_balance', $c + ['year' => 2026, 'month' => 10, 'original_filename' => 'balanta.pdf', 'storage_path' => 'balances/x.pdf', 'status' => 'completed']);
        $this->insert('trial_balance_row', ['trial_balance_id' => $this->ids['trialBalance'], 'account_code' => '5121', 'account_name' => 'Conturi la banci in lei']);
        $this->insert('product_code_claim', $c + ['code' => 'P' . random_int(100000, 999999)]);

        // A summary row for a month with no invoices: a rebuild drops it.
        $this->insert('party_month_stats', $c + ['party_type' => 'client', 'party_id' => '*', 'month' => '2020-01-01']);

        return $companyId;
    }

    /**
     * Inserts a row, filling the required columns the caller left out with neutral values.
     */
    private function insert(string $table, array $values): string
    {
        $columns = $this->conn->fetchAllAssociative(
            "SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL",
            [$table],
        );
        foreach ($columns as $column) {
            $name = $column['COLUMN_NAME'];
            if (array_key_exists($name, $values)) {
                continue;
            }
            $values[$name] = match ($column['DATA_TYPE']) {
                'char' => $name === 'id' ? Uuid::v7()->toRfc4122() : throw new \LogicException("$table.$name needs a value"),
                'varchar' => 'x',
                'text', 'mediumtext', 'longtext' => '',
                'json' => '[]',
                'date' => '2026-11-10',
                'datetime' => '2026-11-10 10:00:00',
                default => 0,
            };
        }

        $quoted = [];
        foreach ($values as $name => $value) {
            $quoted[$this->conn->quoteIdentifier($name)] = $value;
        }
        $this->conn->insert($this->conn->quoteIdentifier($table), $quoted);

        return (string) ($values['id'] ?? '');
    }

    private function removeCompany(string $companyId): void
    {
        $conn = $this->conn;
        if ($conn->isTransactionActive()) {
            $conn->rollBack();
        }
        if ($conn->fetchOne('SELECT 1 FROM company WHERE id = ?', [$companyId]) === false) {
            return;
        }
        $purger = self::getContainer()->get(CompanyDataPurger::class);
        $storage = $this->storage($companyId);
        foreach ($purger->deletionFiles($conn, $companyId) as $path) {
            if ($storage->fileExists($path)) {
                $storage->delete($path);
            }
        }
        $purger->purgeForDeletion($conn, $companyId);
        $conn->executeStatement('DELETE FROM company WHERE id = ?', [$companyId]);
    }

    private function storage(string $companyId): FilesystemOperator
    {
        return self::getContainer()->get(OrganizationStorageResolver::class)->resolveForCompany($this->em->find(Company::class, $companyId));
    }

    /**
     * Rows of the company in every table with a foreign key to company, read from the schema,
     * and in the children of those tables that a deletion has to clear first.
     *
     * @return array<string, int>
     */
    private function companyRows(string $companyId): array
    {
        $rows = [];
        foreach (ForeignKeyMap::load($this->conn)->to('company') as $key) {
            if ($key['table'] !== 'company' && $key['onDelete'] !== 'SET NULL') {
                $rows[$key['table'] . '.' . $key['column']] = (int) $this->conn->fetchOne(sprintf('SELECT COUNT(*) FROM `%s` WHERE `%s` = ?', $key['table'], $key['column']), [$companyId]);
            }
        }
        $children = [
            'webhook_delivery' => 'SELECT COUNT(*) FROM webhook_delivery d JOIN webhook_endpoint e ON e.id = d.endpoint_id WHERE e.company_id = ?',
            'dosar_file' => 'SELECT COUNT(*) FROM dosar_file f JOIN dosar d ON d.id = f.dosar_id WHERE d.company_id = ?',
            'einvoice_submission' => 'SELECT COUNT(*) FROM einvoice_submission s JOIN invoice i ON i.id = s.invoice_id WHERE i.company_id = ?',
            'invoice_line' => 'SELECT COUNT(*) FROM invoice_line l JOIN invoice i ON i.id = l.invoice_id WHERE i.company_id = ?',
            'receipt_line' => 'SELECT COUNT(*) FROM receipt_line l JOIN receipt r ON r.id = l.receipt_id WHERE r.company_id = ?',
            'trial_balance_row' => 'SELECT COUNT(*) FROM trial_balance_row r JOIN trial_balance b ON b.id = r.trial_balance_id WHERE b.company_id = ?',
        ];
        foreach ($children as $table => $sql) {
            $rows[$table] = (int) $this->conn->fetchOne($sql, [$companyId]);
        }
        ksort($rows);

        return $rows;
    }

    /**
     * Rows that only a deletion clears, one in each table with a foreign key to company that
     * seedCompany() leaves empty, plus the files of the SPV document, the declaration and the
     * backup archive. Returns the storage keys of those files.
     *
     * @return list<string>
     */
    private function seedCompanyBound(string $companyId): array
    {
        $c = ['company_id' => $companyId];
        $userId = (string) $this->conn->fetchOne('SELECT id FROM `user` ORDER BY created_at LIMIT 1');
        $membershipId = (string) $this->conn->fetchOne('SELECT id FROM organization_membership ORDER BY id LIMIT 1');
        self::assertNotSame('', $userId, 'fixtures must provide a user');
        self::assertNotSame('', $membershipId, 'fixtures must provide a membership');
        $unique = static fn (string $prefix): string => $prefix . bin2hex(random_bytes(6));

        $storage = $this->storage($companyId);
        $files = [
            'spv' => sprintf('spv/%s/notificari/%s.pdf', $companyId, Uuid::v7()->toRfc4122()),
            'xml' => sprintf('declarations/%s/d300/%s.xml', $companyId, Uuid::v7()->toRfc4122()),
            'pdf' => sprintf('declarations/%s/d300/%s.pdf', $companyId, Uuid::v7()->toRfc4122()),
            'recipisa' => sprintf('declarations/%s/d300/%s_recipisa.pdf', $companyId, Uuid::v7()->toRfc4122()),
            'backup' => sprintf('backups/%s/%s.zip', $companyId, Uuid::v7()->toRfc4122()),
        ];
        foreach ($files as $path) {
            $storage->write($path, 'test file');
        }

        $this->insert('backup_job', $c + ['type' => 'backup', 'status' => 'completed', 'progress' => 100, 'storage_path' => $files['backup'], 'initiated_by_id' => $userId]);
        $this->insert('spv_document', $c + ['anaf_message_id' => $unique('spv'), 'message_type' => 'notificare', 'category' => 'notificari', 'severity' => 'info', 'pdf_path' => $files['spv']]);
        $this->insert('spv_request', $c + ['request_type' => 'fisa_platitor', 'params' => '{}', 'status' => 'pending']);
        $this->insert('tax_declaration', $c + ['type' => 'd300', 'status' => 'draft', 'year' => 2026, 'month' => 10, 'period_type' => 'monthly', 'xml_path' => $files['xml'], 'pdf_path' => $files['pdf'], 'recipisa_path' => $files['recipisa']]);
        $this->insert('cash_movement', $c + ['movement_date' => '2026-11-10', 'kind' => 'deposit', 'direction' => 'in', 'amount' => '50.00', 'currency' => 'RON']);
        $endpoint = $this->insert('webhook_endpoint', $c + ['url' => 'https://hooks.example.test/storno', 'events' => '[]', 'secret' => $unique('whsec_'), 'is_active' => 1]);
        $this->insert('webhook_delivery', ['endpoint_id' => $endpoint, 'event_type' => 'invoice.created', 'payload' => '{}', 'attempt' => 1, 'status' => 'success', 'triggered_at' => '2026-11-10 10:00:00']);
        $this->insert('company_einvoice_config', $c + ['provider' => 'anaf', 'enabled' => 1, 'updated_at' => '2026-11-10 10:00:00']);
        $this->insert('email_unsubscribe', $c + ['email' => $unique('client') . '@example.test', 'unsubscribed_at' => '2026-11-10 10:00:00', 'category' => 'invoices']);
        $this->insert('stripe_app_token', $c + ['user_id' => $userId, 'stripe_account_id' => $unique('acct_'), 'access_token' => $unique('at_'), 'refresh_token' => $unique('rt_'), 'expires_at' => '2026-12-10 10:00:00']);
        $this->insert('stripe_app_device_code', $c + ['device_code' => $unique('dc_'), 'user_code' => strtoupper(bin2hex(random_bytes(4))), 'stripe_account_id' => $unique('acct_'), 'expires_at' => '2026-12-10 10:00:00']);
        $this->insert('stripe_connect_account', $c + ['stripe_account_id' => $unique('acct_'), 'charges_enabled' => 0, 'payouts_enabled' => 0, 'details_submitted' => 0, 'onboarding_complete' => 0, 'payment_enabled_by_default' => 0, 'allow_partial_payments' => 0, 'notify_on_payment' => 0]);
        $this->insert('invoice_share_token', $c + ['invoice_id' => $this->ids['invoice'], 'token' => $unique('share'), 'status' => 'active', 'expires_at' => '2026-12-10 10:00:00', 'payment_enabled' => 0]);
        $vehicle = $this->insert('vehicle', $c + ['plate' => 'B-00-TST', 'ownership' => 'owned', 'active' => 1, 'updated_at' => '2026-11-10 10:00:00']);
        $this->insert('expiry_item', $c + ['vehicle_id' => $vehicle, 'kind' => 'itp', 'label' => 'ITP', 'expires_at' => '2027-01-10', 'remind_days_before' => 30, 'notified' => '[]', 'updated_at' => '2026-11-10 10:00:00']);
        $this->insert('dosar_file', ['dosar_id' => $this->ids['dosar'], 'kind' => 'contract', 'name' => 'contract.pdf', 'path' => 'dosare/x.pdf', 'size' => 10, 'mime' => 'application/pdf']);
        $this->insert('membership_allowed_companies', $c + ['organization_membership_id' => $membershipId]);
        $this->insert('user_dashboard_config', $c + ['user_id' => $userId, 'widgets' => '[]']);
        $this->insert('pdf_template_config', $c + ['template_slug' => 'classic', 'show_logo' => 1, 'show_bank_info' => 1, 'bank_display_section' => 'footer', 'bank_display_mode' => 'all']);
        $this->insert('product_category', $c + ['name' => 'Servicii', 'sort_order' => 1]);
        $this->insert('email_log', $c + ['to_email' => $unique('client') . '@example.test', 'subject' => 'Factura', 'status' => 'sent']);
        $this->insert('anaf_token_link', $c + ['user_id' => $userId, 'token' => $unique('link'), 'expires_at' => '2026-12-10 10:00:00']);
        $this->insert('product_grouping_suggestion', $c);
        $this->insert('email_template', $c + ['name' => 'Implicit', 'subject' => 'Factura', 'body' => 'Corp']);
        $this->insert('vat_rate', $c + ['rate' => '19.00', 'label' => '19%', 'category_code' => 'S']);
        $this->insert('bank_account', $c + ['iban' => 'RO49AAAA1B31007593840000', 'currency' => 'RON']);
        $this->insert('borderou_transaction', $c);
        $this->insert('efactura_message', $c + ['anaf_message_id' => $unique('ef')]);
        $this->insert('recurring_invoice', $c + ['currency' => 'RON']);
        $this->insert('delivery_note', $c + ['currency' => 'RON']);

        return array_values($files);
    }
}
