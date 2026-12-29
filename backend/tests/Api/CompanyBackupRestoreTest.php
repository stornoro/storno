<?php

namespace App\Tests\Api;

use App\Entity\Company;
use App\Message\DeleteCompanyDataMessage;
use App\Message\RestoreBackupMessage;
use App\MessageHandler\DeleteCompanyDataHandler;
use App\MessageHandler\RestoreBackupHandler;
use App\Service\Backup\CompanyBackupService;
use App\Service\Backup\CompanyRestoreService;
use App\Service\CompanyDataPurger;
use App\Service\Storage\OrganizationStorageResolver;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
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
        // A backup job row is not purged and its foreign key to the company does not cascade, so
        // the final DELETE of the company fails. Nothing the purge deleted may stay deleted.
        $companyId = $this->seedCompany();
        $this->insert('backup_job', ['company_id' => $companyId, 'type' => 'backup', 'status' => 'completed', 'progress' => 100]);
        $before = $this->counts($companyId);
        $this->conn->executeStatement('UPDATE company SET deleted_at = NOW() WHERE id = ?', [$companyId]);
        $this->em->clear();

        $thrown = null;
        try {
            self::getContainer()->get(DeleteCompanyDataHandler::class)(new DeleteCompanyDataMessage($companyId));
        } catch (\Doctrine\DBAL\Exception $e) {
            $thrown = $e;
        }

        self::assertNotNull($thrown, 'the deletion should have failed');
        self::assertStringContainsString('foreign key', strtolower($thrown->getMessage()));

        self::assertFalse($this->conn->isTransactionActive());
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
    private function runRestore(string $companyId, string $zip, bool $purge): array
    {
        $jobId = Uuid::v7()->toRfc4122();
        $storagePath = sprintf('backups/%s/restore-%s.zip', $companyId, $jobId);
        $company = $this->em->find(Company::class, $companyId);
        self::getContainer()->get(OrganizationStorageResolver::class)->resolveForCompany($company)->write($storagePath, $zip);
        $this->insert('backup_job', ['id' => $jobId, 'company_id' => $companyId, 'type' => 'restore', 'status' => 'pending', 'progress' => 0, 'storage_path' => $storagePath]);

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
        $conn->executeStatement('DELETE s FROM einvoice_submission s JOIN invoice i ON i.id = s.invoice_id WHERE i.company_id = ?', [$companyId]);
        foreach (['dosar', 'product_alias', 'supplier_product_mapping', 'backup_job'] as $table) {
            $conn->executeStatement("DELETE FROM `$table` WHERE company_id = ?", [$companyId]);
        }
        self::getContainer()->get(CompanyDataPurger::class)->purge($conn, $companyId);
        $conn->executeStatement('DELETE FROM company WHERE id = ?', [$companyId]);
    }
}
