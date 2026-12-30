<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Command\Receipt\RenameBonFiscalCommand;
use App\Entity\Company;
use App\Entity\PdfTemplateConfig;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

/**
 * app:receipts:rename-bon-fiscal on a company of its own: the dry run writes nothing,
 * --apply renames receipt templates only, other stored texts are reported and kept.
 */
class RenameBonFiscalCommandTest extends KernelTestCase
{
    private const OLD_BODY = "Va transmitem alaturat bonul fiscal **nr. [[receipt_number]]**.\n\n### Detalii bon fiscal\n\nPentru orice intrebare legata de acest bon fiscal, nu ezitati sa ne contactati.";

    private Connection $conn;
    private Company $company;

    protected function setUp(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->conn = self::getContainer()->get(Connection::class);

        $template = $em->getRepository(Company::class)->findOneBy([]);
        self::assertNotNull($template, 'fixtures must provide a company');
        $this->company = (new Company())
            ->setOrganization($template->getOrganization())
            ->setName('Redenumire bon test ' . bin2hex(random_bytes(3)))
            ->setCif(random_int(10000000, 99999999))
            ->setCity('Bucuresti')
            ->setState('B')
            ->setCountry('RO');
        $em->persist($this->company);
        $em->flush();
    }

    protected function tearDown(): void
    {
        $c = $this->company->getId()->toRfc4122();
        $this->conn->executeStatement('DELETE FROM email_template WHERE company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM pdf_template_config WHERE company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM company WHERE id = ?', [$c]);
        parent::tearDown();
    }

    public function testRenameKeepsTheCaseOfTheFirstWord(): void
    {
        $cases = [
            'Bon fiscal 12' => 'Bon 12',
            'bon fiscal' => 'bon',
            'Bonul fiscal nu poate' => 'Bonul nu poate',
            'bonul fiscal' => 'bonul',
            'datele bonului fiscal' => 'datele bonului',
            'BON FISCAL' => 'BON',
            'Detalii bon fiscal:' => 'Detalii bon:',
            // Not the phrase: other words, the plural adjective, a word that only ends in "bon".
            'cod fiscal' => 'cod fiscal',
            'bonuri fiscale' => 'bonuri fiscale',
            'carbon fiscal' => 'carbon fiscal',
        ];
        foreach ($cases as $before => $after) {
            $this->assertSame($after, RenameBonFiscalCommand::rename($before), $before);
        }

        $phrases = [];
        RenameBonFiscalCommand::rename('Bon fiscal / bon fiscal / bon fiscal', $phrases);
        $this->assertSame(['Bon fiscal' => 1, 'bon fiscal' => 2], $phrases);
    }

    public function testDryRunReportsAndApplyRenamesReceiptTemplatesOnly(): void
    {
        $receiptId = $this->insertTemplate('receipt', 'Bon fiscal [[receipt_number]] - [[company_name]]', self::OLD_BODY);
        $cleanReceiptId = $this->insertTemplate('receipt', 'Bon [[receipt_number]]', 'Va transmitem bonul.');
        $invoiceBody = 'Factura emisa pentru bonul fiscal [[invoice_number]].';
        $invoiceId = $this->insertTemplate('invoice', 'Factura [[invoice_number]]', $invoiceBody);
        $pdfId = $this->insertPdfConfig(['receipt_title' => ['text' => 'BON FISCAL']]);

        $tester = $this->tester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();

        $this->assertStringContainsString('Dry run: nothing written', $display);
        $this->assertStringContainsString('email_template.subject (receipt)', $display);
        $this->assertStringContainsString('"Bon fiscal" x', $display);
        $this->assertStringContainsString('"bon fiscal" x', $display);
        $this->assertStringContainsString('email_template.body (other categories)', $display);
        $this->assertStringContainsString('pdf_template_config.label_overrides', $display);
        // Only the matched phrase is shown, never the rest of a customer's text.
        $this->assertStringNotContainsString('nu ezitati', $display);
        $this->assertStringNotContainsString('Factura emisa', $display);
        $this->assertSame('Bon fiscal [[receipt_number]] - [[company_name]]', $this->subject($receiptId));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--apply' => true]));
        $this->assertStringContainsString('receipt email template field(s) updated', $tester->getDisplay());

        $this->assertSame('Bon [[receipt_number]] - [[company_name]]', $this->subject($receiptId));
        $this->assertSame(
            "Va transmitem alaturat bonul **nr. [[receipt_number]]**.\n\n### Detalii bon\n\nPentru orice intrebare legata de acest bon, nu ezitati sa ne contactati.",
            $this->body($receiptId),
        );
        $this->assertSame('Va transmitem bonul.', $this->body($cleanReceiptId));
        $this->assertSame($invoiceBody, $this->body($invoiceId));
        $this->assertSame(
            ['receipt_title' => ['text' => 'BON FISCAL']],
            json_decode((string) $this->conn->fetchOne('SELECT label_overrides FROM pdf_template_config WHERE id = ?', [$pdfId]), true),
        );

        // A second run finds nothing left to change in receipt templates of this company.
        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertSame('Bon [[receipt_number]] - [[company_name]]', $this->subject($receiptId));
    }

    public function testDryRunAndApplyTogetherAreRefused(): void
    {
        $this->assertSame(Command::INVALID, $this->tester()->execute(['--apply' => true, '--dry-run' => true]));
    }

    private function tester(): CommandTester
    {
        $application = new Application(self::$kernel);

        return new CommandTester($application->find('app:receipts:rename-bon-fiscal'));
    }

    private function insertTemplate(string $category, string $subject, string $body): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->conn->insert('email_template', [
            'id' => $id,
            'company_id' => $this->company->getId()->toRfc4122(),
            'name' => 'Sablon test',
            'subject' => $subject,
            'body' => $body,
            'is_default' => 0,
            'category' => $category,
            'created_at' => '2026-01-15 10:00:00',
        ]);

        return $id;
    }

    /** @param array<string, array<string, mixed>> $overrides */
    private function insertPdfConfig(array $overrides): string
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $config = (new PdfTemplateConfig())->setCompany($this->company)->setLabelOverrides($overrides);
        $em->persist($config);
        $em->flush();

        return $config->getId()->toRfc4122();
    }

    private function subject(string $id): string
    {
        return (string) $this->conn->fetchOne('SELECT subject FROM email_template WHERE id = ?', [$id]);
    }

    private function body(string $id): string
    {
        return (string) $this->conn->fetchOne('SELECT body FROM email_template WHERE id = ?', [$id]);
    }
}
