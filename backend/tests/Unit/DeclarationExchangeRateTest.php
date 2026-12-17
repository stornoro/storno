<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Client;
use App\Entity\Company;
use App\Entity\Invoice;
use App\Entity\InvoiceLine;
use App\Entity\Payment;
use App\Entity\Supplier;
use App\Enum\InvoiceDirection;
use App\Repository\BankAccountRepository;
use App\Repository\InvoiceRepository;
use App\Repository\PaymentRepository;
use App\Repository\TaxDeclarationRepository;
use App\Service\Anaf\EFacturaXmlParser;
use App\Service\Declaration\DeclarationFigures;
use App\Service\Declaration\InvoiceRonConverter;
use App\Service\Declaration\MissingExchangeRateException;
use App\Service\Declaration\Populator\D300Populator;
use App\Service\Declaration\Populator\D301Populator;
use App\Service\Declaration\Populator\D390Populator;
use App\Service\Declaration\Populator\D392Populator;
use App\Service\Declaration\Populator\D393Populator;
use App\Service\Declaration\Populator\D394Populator;
use App\Service\Declaration\Populator\D406Populator;
use App\Service\Declaration\RonConversion;
use App\Tests\Support\FakeRates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Foreign currency invoices in the returns: the stored rate, else the last BNR rate before the tax
 * date, and no return at all when neither exists.
 */
class DeclarationExchangeRateTest extends TestCase
{
    /** Friday 6 March and Monday 9 March 2026. */
    private const BNR = [
        '2026-02-27' => ['USD' => '4.0000'],
        '2026-03-06' => ['USD' => '4.4000', 'EUR' => '5.1000'],
        '2026-03-09' => ['USD' => '4.5000', 'EUR' => '5.2000'],
    ];

    private Company $company;

    protected function setUp(): void
    {
        $this->company = (new Company())->setName('Firma Exemplu SRL')->setCif(12345674)->setCountry('RO')->setCity('Bacau')->setState('BC');
        $this->company->setVatPayer(true);
    }

    /** @return iterable<string, array{string}> */
    public static function domesticReturns(): iterable
    {
        yield 'D300' => ['d300'];
        yield 'D394' => ['d394'];
        yield 'D406' => ['d406'];
    }

    #[DataProvider('domesticReturns')]
    public function testStoredRateIsUsedAsIs(string $type): void
    {
        self::assertSame(['5000', '1050'], $this->sales($type, [$this->sale('1000.00', '210.00', rate: '5.0000')]));
    }

    #[DataProvider('domesticReturns')]
    public function testMissingOrZeroRateTakesTheLastBnrRateBeforeTheTaxDate(string $type): void
    {
        self::assertSame(['4400', '924'], $this->sales($type, [$this->sale('1000.00', '210.00')]), 'the rate published on 9 March is for 10 March');
        self::assertSame(['4400', '924'], $this->sales($type, [$this->sale('1000.00', '210.00', rate: '0.0000')]));
    }

    #[DataProvider('domesticReturns')]
    public function testAStornoTakesTheRateOfTheOriginal(string $type): void
    {
        $original = $this->sale('1000.00', '210.00', date: '2026-03-02');
        $storno = $this->sale('-1000.00', '-210.00', date: '2026-03-20')->setParentDocument($original);
        $other = $this->sale('100.00', '21.00', rate: '5.0000');

        self::assertSame(['500', '105'], $this->sales($type, [$original, $storno, $other]));

        $original->setExchangeRate('4.3210');
        self::assertSame(['500', '105'], $this->sales($type, [$original, $storno, $other]));
    }

    #[DataProvider('domesticReturns')]
    public function testWithoutAnyRateTheReturnIsRefused(string $type): void
    {
        $invoices = [$this->sale('1000.00', '210.00'), $this->sale('10.00', '2.10'), $this->sale('5.00', '1.05', currency: 'EUR'), $this->sale('7.00', '1.47', currency: 'RON')];
        try {
            $this->sales($type, $invoices, []);
            self::fail('a return with unknown amounts must not be generated');
        } catch (MissingExchangeRateException $e) {
            self::assertSame(['EUR' => 1, 'USD' => 2], $e->documents);
            self::assertStringContainsString('1 factura in EUR, 2 facturi in USD', $e->getMessage());
            self::assertInstanceOf(\InvalidArgumentException::class, $e, 'the API answers 400 with the message');
        }
    }

    #[DataProvider('domesticReturns')]
    public function testReceivedInvoiceWithoutARateIsConverted(string $type): void
    {
        $data = $this->data($type, [$this->purchase('1000.00', '210.00', 'EUR')]);
        $figures = DeclarationFigures::fromData($type, $data);
        $keys = ['d300' => ['deductible_base', 'deductible_vat'], 'd394' => ['purchases_base', 'purchases_vat'], 'd406' => ['purchases_net', 'purchases_vat']][$type];

        self::assertEquals([5100, 1071], [$figures[$keys[0]], $figures[$keys[1]]]);
    }

    #[DataProvider('domesticReturns')]
    public function testTheOldResultCanStillBeComputedForComparison(string $type): void
    {
        $converter = new InvoiceRonConverter(FakeRates::of([]));
        $invoices = [$this->sale('1000.00', '210.00'), $this->sale('100.00', '21.00', rate: '5.0000')];
        $old = $converter->withMissingRateAsOne(fn (): array => $this->populator($type, $invoices, [], $converter)->populate($this->company, 2026, 3, 'monthly'));
        self::assertSame(['1500', '315'], self::salesOf($type, $old));

        $this->expectException(MissingExchangeRateException::class);
        $this->populator($type, $invoices, [], $converter)->populate($this->company, 2026, 3, 'monthly');
    }

    public function testThousandsOfInvoicesReadTheRatesOnce(): void
    {
        $invoices = [];
        for ($i = 0; $i < 3000; ++$i) {
            $invoices[] = $this->sale('10.00', '2.10', date: sprintf('2026-03-%02d', $i % 28 + 1));
        }
        $this->data('d300', $invoices);

        self::assertSame(1, FakeRates::$requests);
    }

    public function testAnOutageIsNotWaitedForOnEveryDay(): void
    {
        $down = new \Symfony\Component\HttpClient\MockHttpClient(static function () use (&$requests): never {
            ++$requests;
            throw new \Symfony\Component\HttpClient\Exception\TransportException('offline');
        });
        $cache = new \Symfony\Component\Cache\Adapter\ArrayAdapter();
        $rates = new \App\Service\ExchangeRateService($down, $cache, $cache, new \Psr\Log\NullLogger());
        for ($day = 1; $day <= 28; ++$day) {
            self::assertNull($rates->getRateValidOn('USD', new \DateTime(sprintf('2026-03-%02d', $day))));
        }
        self::assertLessThanOrEqual(4, $requests);
    }

    public function testRoundingIsHalfAwayFromZeroAndSymmetricForAStorno(): void
    {
        self::assertSame('4.98', RonConversion::convert('1.00', '4.9750'), 'bcmul alone gives 4.97');
        self::assertSame('-4.98', RonConversion::convert('-1.00', '4.9750'));
        self::assertSame('4.97', RonConversion::convert('1.00', '4.9749'));
        self::assertSame('12.34', RonConversion::convert('12.34', '1.0000'));
    }

    public function testD301UsesTheDatedRateAndRefusesWithoutOne(): void
    {
        $invoice = $this->purchase('100.00', '0.00', 'EUR', 'DE');
        $section = $this->data('d301', [$invoice])['sections'][0];
        self::assertSame(['5.1000', '510'], [$section['curs_valutar'], $section['baza']]);

        $this->expectException(MissingExchangeRateException::class);
        $this->data('d301', [$invoice], []);
    }

    public function testRecapitulativeReturnsAreInLei(): void
    {
        $goods = $this->sale('100.00', '0.00', currency: 'EUR', country: 'DE', category: 'K');
        $services = $this->sale('10.00', '0.00', currency: 'EUR', country: 'DE', category: 'AE', rate: '5.0000');

        self::assertSame('560.00', $this->data('d390', [$goods, $services])['rezumat']['totalBaza']);
        self::assertSame('510.00', $this->data('d392', [$goods, $services])['rezumat']['bazaL']);
        self::assertSame('50.00', $this->data('d393', [$goods, $services])['rezumat']['bazaP']);

        foreach (['d390', 'd392'] as $type) {
            try {
                $this->data($type, [$goods, $services], []);
                self::fail($type);
            } catch (MissingExchangeRateException $e) {
                self::assertSame(['EUR' => 1], $e->documents);
            }
        }
    }

    public function testD406PaymentsUseTheInvoiceRateOrTheRateOfThePaymentDay(): void
    {
        $invoice = $this->sale('100.00', '21.00');
        $payment = fn (string $amount, string $currency): Payment => (new Payment())->setCompany($this->company)->setInvoice($invoice)
            ->setAmount($amount)->setCurrency($currency)->setPaymentDate(new \DateTime('2026-03-20'))->setPaymentMethod('bank_transfer');

        $data = $this->data('d406', [$invoice], payments: [$payment('100.00', 'USD'), $payment('10.00', 'EUR'), $payment('7.00', 'RON')]);

        self::assertSame(['440.00', '52.00', '7.00'], array_column($data['payments'], 'amount'));
        self::assertSame('499.00', $data['totals']['payments']['received']);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function supplierAmounts(): iterable
    {
        yield 'same rate as BNR, only rounded' => ['21.00', '107.10', '5.1000'];
        yield 'small VAT, where the quotient is inexact' => ['0.07', '0.36', '5.1000'];
        yield 'the supplier used another rate' => ['21.00', '105.00', '5.0000'];
        yield 'the same number in both currencies' => ['21.00', '21.00', '5.1000'];
        yield 'no VAT' => ['0.00', '0.00', '5.1000'];
    }

    #[DataProvider('supplierAmounts')]
    public function testRateOfAReceivedDocument(string $vat, string $vatInLei, string $expected): void
    {
        self::assertSame($expected, FakeRates::of(self::BNR)->getDocumentRate('EUR', new \DateTime('2026-03-09'), $vat, $vatInLei));
        self::assertNull(FakeRates::of([])->getDocumentRate('EUR', new \DateTime('2026-03-09'), $vat, $vatInLei), 'nothing to check it against');
    }

    public function testTheParserReadsTheVatInLei(): void
    {
        $xml = static fn (string $extra): string => '<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2" xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">'
            . '<cbc:ID>F-1</cbc:ID><cbc:IssueDate>2026-03-09</cbc:IssueDate><cbc:DocumentCurrencyCode>EUR</cbc:DocumentCurrencyCode>'
            . '<cac:TaxTotal><cbc:TaxAmount currencyID="EUR">21.00</cbc:TaxAmount></cac:TaxTotal>' . $extra . '</Invoice>';
        $parser = new EFacturaXmlParser();

        $parsed = $parser->parse($xml('<cac:TaxTotal><cbc:TaxAmount currencyID="RON">107.10</cbc:TaxAmount></cac:TaxTotal>'));
        self::assertSame(['21.00', '107.10'], [$parsed->vatTotal, $parsed->vatTotalInLei]);
        self::assertNull($parser->parse($xml(''))->vatTotalInLei);
    }

    /** @param Invoice[] $invoices @return array{string, string} base and VAT of the sales, whole lei */
    private function sales(string $type, array $invoices, array $bnr = self::BNR): array
    {
        return self::salesOf($type, $this->data($type, $invoices, $bnr));
    }

    /** @return array{string, string} */
    private static function salesOf(string $type, array $data): array
    {
        $f = DeclarationFigures::fromData($type, $data);
        $keys = ['d300' => ['collected_base', 'collected_vat'], 'd394' => ['sales_base', 'sales_vat'], 'd406' => ['sales_net', 'sales_vat']][$type];

        return array_map(static fn (string $key): string => bcadd($f[$key], '0', 0), $keys);
    }

    /** @param Invoice[] $invoices @param Payment[] $payments */
    private function data(string $type, array $invoices, array $bnr = self::BNR, array $payments = []): array
    {
        return $this->populator($type, $invoices, $payments, new InvoiceRonConverter(FakeRates::of($bnr)))->populate($this->company, 2026, 3, 'monthly');
    }

    private function populator(string $type, array $invoices, array $payments, InvoiceRonConverter $converter): \App\Service\Declaration\DeclarationDataPopulatorInterface
    {
        $repo = $this->createMock(InvoiceRepository::class);
        $repo->method('findForVatReturn')->willReturn($invoices);
        $repo->method('iterateByCompanyFiltered')->willReturnCallback(static function () use ($invoices): \Generator {
            yield from $invoices;
        });
        $paymentRepo = $this->createMock(PaymentRepository::class);
        $paymentRepo->method('findByCompanyAndDirectionFiltered')->willReturnCallback(
            static fn (Company $c, InvoiceDirection $d): array => $d === InvoiceDirection::OUTGOING ? $payments : [],
        );

        return match ($type) {
            'd300' => new D300Populator($repo, $converter, $this->createMock(TaxDeclarationRepository::class)),
            'd301' => new D301Populator($repo, $converter),
            'd390' => new D390Populator($repo, $converter),
            'd392' => new D392Populator($repo, $converter),
            'd393' => new D393Populator($repo, $converter),
            'd394' => new D394Populator($repo, $converter),
            'd406' => new D406Populator($repo, $converter, $paymentRepo, $this->createMock(BankAccountRepository::class), null, '1.0.0'),
        };
    }

    private function sale(string $net, string $vat, string $currency = 'USD', ?string $rate = null, string $date = '2026-03-09', string $country = 'RO', string $category = 'S'): Invoice
    {
        $client = (new Client())->setCompany($this->company)->setName('Client Exemplu')->setCountry($country)->setCui('87654321')->setIsVatPayer(true)->setCity('Cluj-Napoca');

        return $this->invoice($net, $vat, $currency, $category, $date)->setDirection(InvoiceDirection::OUTGOING)
            ->setExchangeRate($rate)->setClient($client)->setReceiverCif(self::validCui())->setReceiverName('Client Exemplu');
    }

    private function purchase(string $net, string $vat, string $currency, string $country = 'RO'): Invoice
    {
        $supplier = (new Supplier())->setCompany($this->company)->setName('Furnizor Exemplu')->setCountry($country)->setCif(self::validCui())->setIsVatPayer(true)->setCity('Cluj-Napoca');

        return $this->invoice($net, $vat, $currency, 'S', '2026-03-09')->setDirection(InvoiceDirection::INCOMING)
            ->setSupplier($supplier)->setSenderCif(self::validCui())->setSenderName('Furnizor Exemplu');
    }

    private function invoice(string $net, string $vat, string $currency, string $category, string $date): Invoice
    {
        $line = (new InvoiceLine())->setDescription('Linie')->setQuantity('1.00')->setUnitOfMeasure('buc')->setUnitPrice($net)
            ->setLineTotal($net)->setVatRate((float) $vat === 0.0 ? '0.00' : '21.00')->setVatAmount($vat)->setVatCategoryCode($category);

        return (new Invoice())->setCompany($this->company)->setNumber('EX-1')->setCurrency($currency)->setIssueDate(new \DateTime($date))
            ->setSubtotal($net)->setVatTotal($vat)->setTotal(bcadd($net, $vat, 2))->addLine($line);
    }

    /** A made-up CUI with a correct control digit. */
    private static function validCui(): string
    {
        $sum = 0;
        foreach (str_split('007654321') as $i => $digit) {
            $sum += (int) $digit * [7, 5, 3, 2, 1, 7, 5, 3, 2][$i];
        }

        return '7654321' . ($sum * 10 % 11 % 10);
    }
}
