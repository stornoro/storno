<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Product\LineHints;
use App\Service\Product\ProductNameNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProductNameNormalizerTest extends TestCase
{
    private const TV = 'Ab. Cablu TV, mentenanta si alte servicii cf. 4000000001 din 15.03.2023 af. ';
    private const NET = 'Ab. Internet, mentenanta si alte servicii cf. 4000000001 din 15.03.2023 af. ';

    /**
     * @return iterable<string, array{0: string, 1: string, 2: bool, 3: ?string}> two texts, same product, name of the group
     */
    public static function pairs(): iterable
    {
        $tvName = 'Ab. Cablu TV, mentenanta si alte servicii cf. 4000000001 din 15.03.2023';

        // Only the period differs: one product.
        yield 'telecom july and october' => [self::TV . '01.07.2026 - 31.07.2026', self::TV . '01.10.2026 - 31.10.2026', true, $tvName];
        yield 'telecom december and november' => [self::TV . '01.12.2026 - 31.12.2026', self::TV . '01.11.2026 - 30.11.2026', true, $tvName];
        yield 'telecom cut at 100 characters' => [self::TV . '01.01.202', self::TV . '01.10.2026 - 31.10.2026', true, null];
        yield 'internet november and october' => [self::NET . '01.11.2026 - 30.11.2026', self::NET . '01.10.2026 - 31.10.2026', true, 'Ab. Internet, mentenanta si alte servicii cf. 4000000001 din 15.03.2023'];
        yield 'month names' => ['Chirie octombrie 2026', 'Chirie noiembrie 2026', true, 'Chirie'];
        yield 'month names in capitals' => ['EVIDENTA CONTABILA NOIEMBRIE 2026', 'EVIDENTA CONTABILA OCTOMBRIE 2026', true, 'EVIDENTA CONTABILA'];
        yield 'month names in capitals, september' => ['EVIDENTA CONTABILA OCTOMBRIE 2026', 'EVIDENTA CONTABILA SEPTEMBRIE 2026', true, 'EVIDENTA CONTABILA'];
        yield 'short month name with a dot' => ['Hosting oct. 2026', 'Hosting nov. 2026', true, 'Hosting'];
        yield 'short month name with two-digit year' => ['Hosting oct 26', 'Hosting nov 26', true, 'Hosting'];
        yield 'mai is a month next to a year' => ['Chirie mai 2026', 'Chirie iunie 2026', true, 'Chirie'];
        yield 'english month names' => ['Support July 2026', 'Support August 2026', true, 'Support'];
        yield 'month and year with a slash' => ['Abonament 11/2026', 'Abonament 12/2026', true, 'Abonament'];
        yield 'month and year after luna' => ['Abonament luna 07/2026', 'Abonament luna 08/2026', true, 'Abonament'];
        yield 'month and year with a dot' => ['Mentenanta 07.2026', 'Mentenanta 08.2026', true, 'Mentenanta'];
        yield 'quarter' => ['Servicii IT T3 2026', 'Servicii IT T4 2026', true, 'Servicii IT'];
        yield 'quarter in roman numerals' => ['Servicii trim. III 2026', 'Servicii trim. IV 2026', true, 'Servicii'];
        yield 'half year' => ['Raport sem. I 2026', 'Raport sem. II 2026', true, 'Raport'];
        yield 'date range' => ['Energie electrica 01.11.2026-30.11.2026', 'Energie electrica 01.12.2026-31.12.2026', true, 'Energie electrica'];
        yield 'date range with slashes' => ['Paza obiectiv 01/07/2026-31/07/2026', 'Paza obiectiv 01/08/2026-31/08/2026', true, 'Paza obiectiv'];
        yield 'range opening without a year' => ['Chirie 1.07-31.07.2026', 'Chirie 1.08-31.08.2026', true, 'Chirie'];
        yield 'iso dates' => ['Consultanta 2026-07-01 - 2026-07-31', 'Consultanta 2026-08-01 - 2026-08-31', true, 'Consultanta'];
        yield 'green certificates' => ['Certificate verzi facturate in perioada 01.11.2026-30.11.2026', 'Certificate verzi facturate in perioada 01.10.2026-31.10.2026', true, 'Certificate verzi facturate'];
        yield 'green certificates, september' => ['Certificate verzi facturate in perioada 01.10.2026-31.10.2026', 'Certificate verzi facturate in perioada 01.09.2026-30.09.2026', true, 'Certificate verzi facturate'];
        yield 'contract kept, month removed' => ['Contract nr. 12 din 01.02.2023 chirie iulie 2026', 'Contract nr. 12 din 01.02.2023 chirie august 2026', true, 'Contract nr. 12 din 01.02.2023 chirie'];
        yield 'lead-in word at the end trimmed' => ['Abonament Internet aferent lunii Iulie 2026', 'Abonament Internet aferent lunii August 2026', true, 'Abonament Internet'];
        yield 'spacing around the dash' => ['Energie electrica 01.11.2026-30.11.2026', 'Energie electrica 01.11.2026 - 30.11.2026', true, 'Energie electrica 01.11.2026-30.11.2026'];
        yield 'exact duplicates' => ['Furnizare gaze naturale', 'Furnizare gaze naturale', true, 'Furnizare gaze naturale'];
        yield 'case and diacritics' => ['Chirie spațiu', 'CHIRIE SPATIU', true, 'Chirie spațiu'];
        yield 'model month and year reads as a period' => ['Model 12.2024', 'Model 11.2024', true, 'Model'];

        // From the production dry run of 2.7.84.
        yield 'contract date kept, month removed' => ['Chiria aferenta lunii mai 2026 - conform contract nr 1 / 10.01.2025', 'Chiria aferenta lunii aprilie 2026 - conform contract nr 1 / 10.01.2025', true, 'Chiria - conform contract nr 1 / 10.01.2025'];
        yield 'month abbreviations between slashes' => ['Business Plan - Monthly (13/Mar/26 - 13/Apr/26)', 'Business Plan - Monthly (01/Apr/26 - 01/May/26)', true, 'Business Plan - Monthly'];
        yield 'empty brackets go, text after them stays' => ['Dual - exemplu-optic.ro (10/06/2026 - 09/07/2026)Dedicated IP: Nu', 'Dual - exemplu-optic.ro (10/07/2026 - 09/08/2026)Dedicated IP: Nu', true, 'Dual - exemplu-optic.ro Dedicated IP: Nu'];
        yield 'empty brackets at the end' => ['Essential - srv-server-03 (25/06/2026 - 24/07/2026)', 'Essential - srv-server-03 (25/07/2026 - 24/08/2026)', true, 'Essential - srv-server-03'];
        yield 'lead-in and range dash before text that stays' => ['Ab. Telefonie Mobila cf. 8000000002 din 08.09.2026 af. 01.11.2026 - 30.11.2026 (5.00 EUR)', 'Ab. Telefonie Mobila cf. 8000000002 din 08.09.2026 af. 01.10.2026 - 31.10.2026 (5.00 EUR)', true, 'Ab. Telefonie Mobila cf. 8000000002 din 08.09.2026 (5.00 EUR)'];
        yield 'bracket with a lead-in word only' => ['Chirie Hala C3 — Contract nr. 3 / 11.10.2026 (perioada 20 octombrie – 19 noiembrie)', 'Chirie Hala C3 — Contract nr. 3 / 11.10.2026 (perioada 20 noiembrie – 19 decembrie)', true, 'Chirie Hala C3 — Contract nr. 3 / 11.10.2026'];
        yield 'html line break left by the supplier' => ['CONSUM APA RECE (RGR) lt;br gt;30/11/2025 31/12/2025', 'CONSUM APA RECE (RGR) lt;br gt;31/12/2025 31/01/2026', true, 'CONSUM APA RECE (RGR)'];
        yield 'html line break, encoded' => ['Gaze naturale &lt;br&gt;01.11.2026-30.11.2026', 'Gaze naturale &lt;br&gt;01.12.2026-31.12.2026', true, 'Gaze naturale'];
        yield 'em dash kept as written' => ['Superficie Frunzelor 29 — rată lunară octombrie 2026', 'Superficie Frunzelor 29 — rată lunară noiembrie 2026', true, 'Superficie Frunzelor 29 — rată lunară'];
        yield 'case only, first text kept' => ['Energie Electrica Activa', 'ENERGIE ELECTRICA ACTIVA', true, 'Energie Electrica Activa'];
        yield 'case only, motor fuel' => ['Efix Motorina 51', 'EFIX MOTORINA 51', true, 'Efix Motorina 51'];
        yield 'case of the first text kept when the period goes' => ['Certificate verzi facturate in perioada 01.11.2026-30.11.2026', 'Certificate Verzi facturate in perioada 01.10.2026-31.10.2026', true, 'Certificate verzi facturate'];

        // Anything else differs: two products.
        yield 'contract date after nr / differs' => ['Chirie conform contract NR. 1 / 10.01.2025', 'Chirie conform contract NR. 1 / 12.03.2026', false, null];
        yield 'contract date differs, same month' => ['Chiria aferenta lunii aprilie 2026 - conform contract nr 1 / 10.01.2025', 'Chiria aferenta lunii aprilie 2026 - conform contract nr 1 / 12.03.2026', false, null];
        yield 'contract date after din differs' => ['Servicii cf. contract 77 din 01.02.2025 iulie 2026', 'Servicii cf. contract 77 din 01.03.2025 iulie 2026', false, null];
        yield 'other contract number' => [self::TV . '01.07.2026 - 31.07.2026', str_replace('4000000001', '4010099999', self::TV) . '01.10.2026 - 31.10.2026', false, null];
        yield 'internet is not cable' => [self::TV . '01.11.2026 - 30.11.2026', self::NET . '01.11.2026 - 30.11.2026', false, null];
        yield 'reconnection is its own product' => ['Reconectare neplata cf. 4000000001 din 15.03.2023 af. 23.11.2026 - 23.11.2026', self::TV . '01.11.2026 - 30.11.2026', false, null];
        yield 'other wording, cut short' => ['Ab. Cablu TV, mentenanta, servicii accesorii si asociate cf. 4000000001 din 15.03.2023 af. 01.01.202', self::TV . '01.10.2026 - 31.10.2026', false, null];
        yield 'reinvoiced utilities with amounts' => ['Refacturare utilitati Septembrie 2026 (Tele 51,20; Gazul 40,10 + 2,05)', 'Refacturare utilitati Octombrie 2026 (Tele 52,30; Gazul 44,75)', false, null];
        yield 'invoice number differs' => ['Factura 123 din 01.02.2026', 'Factura 124 din 01.03.2026', false, null];
        yield 'invoice reference with a slash' => ['Transport conform facturii 123/01.02.2026', 'Transport conform facturii 124/01.02.2026', false, null];
        yield 'contract number differs' => ['Contract nr. 12 din 01.02.2023 chirie iulie 2026', 'Contract nr. 13 din 01.02.2023 chirie august 2026', false, null];
        yield 'cable section' => ['Cablu 3x2.5', 'Cablu 3x4', false, null];
        yield 'cable section, same shape' => ['Cablu 3x2.5', 'Cablu 3x1.5', false, null];
        yield 'tyre sizes' => ['Anvelope 205/55 R16', 'Anvelope 195/65 R15', false, null];
        yield 'a lone year: software' => ['Windows 2026', 'Windows 2027', false, null];
        yield 'a lone year: diary' => ['Agenda 2026', 'Agenda 2027', false, null];
        yield 'a lone year: licence' => ['Licenta Office 2026', 'Licenta Office 2027', false, null];
        yield 'only the year after a month' => ['Chirie octombrie 2026', 'Chirie octombrie 2027', false, null];
        yield 'mileage' => ['Revizie 10.000 km', 'Revizie 20.000 km', false, null];
        yield 'serial number' => ['Router SN 2026-0001', 'Router SN 2026-0002', false, null];
        yield 'quantity in the name' => ['Hartie A4 500 coli', 'Hartie A4 250 coli', false, null];
        yield 'weight in the name' => ['Cafea 1kg', 'Cafea 2kg', false, null];
        yield 'mai as a plain word' => ['Servicii mai multe', 'Servicii mai putine', false, null];
        yield 'too little text besides the date' => ['07.2026', '08.2026', false, null];
        yield 'annual report alone' => ['RAPORTARE FINANCIARA ANUALA 2026', 'RAPORTARE FINANCIARA LUNARA 2026', false, null];
    }

    #[DataProvider('pairs')]
    public function testPairs(string $a, string $b, bool $same, ?string $name): void
    {
        $n = new ProductNameNormalizer();
        self::assertSame($same, $n->sameProduct($a, $b), sprintf('"%s" / "%s": %s', $a, $b, $n->compare($a, $b)));
        self::assertSame($same, $n->sameProduct($b, $a), 'the comparison is symmetric');
        if ($name !== null) {
            self::assertSame($name, $n->displayName([$a, $b]));
        }
    }

    public function testOneTextKeepsItsFullName(): void
    {
        $n = new ProductNameNormalizer();
        self::assertSame('RAPORTARE FINANCIARA ANUALA 2026', $n->displayName(['RAPORTARE FINANCIARA ANUALA 2026']));
        self::assertSame('Chirie octombrie 2026', $n->displayName(['  Chirie   octombrie 2026 ']));
    }

    public function testMatchKey(): void
    {
        $n = new ProductNameNormalizer();
        self::assertSame('chirie @ #', $n->matchKey('Chirie Octombrie 2026'));
        self::assertSame($n->matchKey('Chirie octombrie 2026'), $n->matchKey('Chirie noiembrie 2027'));
        self::assertSame('servicii mai multe', $n->matchKey('Servicii mai multe'));
        self::assertSame('energie electrica #.#.#-#.#.#', $n->matchKey('Energie  electrică 01.11.2026 - 30.11.2026'));
        self::assertNotSame($n->matchKey('Ab. Cablu TV'), $n->matchKey('Ab. Internet'));
    }

    public function testTruncatedTextsFindTheirLongForm(): void
    {
        $n = new ProductNameNormalizer();
        $short = self::TV . '01.01.202';
        self::assertTrue($n->mayBeTruncated($short));
        self::assertContains($n->matchKey($short), $n->prefixKeys(self::TV . '01.10.2026 - 31.10.2026'));
        self::assertFalse($n->mayBeTruncated('Abonament 11'));
        // A short name ending in a number is not read as a longer one cut short.
        self::assertFalse($n->sameProduct('Abonament 11', 'Abonament 11/2026'));
    }

    public function testThePeriodOfTheInvoiceDecides(): void
    {
        $n = new ProductNameNormalizer();
        $dec = new LineHints(new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-31'), '4000000001');
        $nov = new LineHints(new \DateTimeImmutable('2026-11-01'), new \DateTimeImmutable('2026-11-30'), '4000000001');

        self::assertTrue($n->sameProduct(self::TV . '01.12.2026 - 31.12.2026', self::TV . '01.11.2026 - 30.11.2026', $dec, $nov));
        self::assertTrue($n->sameProduct(self::TV . '01.12.2026 - 31.12.2026', self::TV . '01.11.2026 - 30.11.2026', $dec));
        // The contract date is not the period, so a different one is another product.
        self::assertFalse($n->sameProduct(self::TV . '01.12.2026 - 31.12.2026', str_replace('15.03.2023', '24.10.2024', self::TV) . '01.11.2026 - 30.11.2026', $dec, $nov));
        self::assertFalse($n->sameProduct(self::TV . '01.12.2026 - 31.12.2026', self::NET . '01.12.2026 - 31.12.2026', $dec, $dec));
        self::assertTrue($n->sameProduct('EVIDENTA CONTABILA NOIEMBRIE 2026', 'EVIDENTA CONTABILA DECEMBRIE 2026', $nov, $dec));
        // A cut date that begins like the period start is the period.
        $jan = new LineHints(new \DateTimeImmutable('2027-01-01'), new \DateTimeImmutable('2027-01-31'));
        self::assertTrue($n->sameProduct(self::TV . '01.01.202', self::TV . '01.12.2026 - 31.12.2026', $jan, $dec));

        // Without a period two delivery dates read as a changing date; with one, a date that is
        // not the period belongs to the name.
        self::assertTrue($n->sameProduct('Livrare marfa 15.07.2026', 'Livrare marfa 16.07.2026'));
        $july = new LineHints(new \DateTimeImmutable('2026-07-01'), new \DateTimeImmutable('2026-07-31'));
        self::assertFalse($n->sameProduct('Livrare marfa 15.07.2026', 'Livrare marfa 16.07.2026', $july, $july));
        // A lone year that is the whole billed year counts as the period.
        $y26 = new LineHints(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31'));
        $y27 = new LineHints(new \DateTimeImmutable('2027-01-01'), new \DateTimeImmutable('2027-12-31'));
        self::assertTrue($n->sameProduct('Abonament anual 2026', 'Abonament anual 2027', $y26, $y27));
    }

    public function testTheContractNumberIsNeverADate(): void
    {
        $n = new ProductNameNormalizer();
        $a = new LineHints(null, null, '2026');
        self::assertFalse($n->sameProduct('Servicii cf. contract 2026 luna 07/2026', 'Servicii cf. contract 2027 luna 08/2026', $a));
    }
}
