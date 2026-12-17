<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Company;
use App\Entity\DocumentSeries;
use App\Entity\Invoice;
use App\Entity\User;
use App\Enum\DocumentStatus;
use App\Enum\InvoiceDirection;
use App\Manager\InvoiceManager;
use App\Repository\ClientRepository;
use App\Repository\DocumentSeriesRepository;
use App\Repository\InvoiceRepository;
use App\Repository\ProductRepository;
use App\Repository\StripeConnectAccountRepository;
use App\Service\Anaf\AnafTokenResolver;
use App\Service\EuVatRateService;
use App\Service\ExchangeRateService;
use App\Service\LicenseManager;
use App\Service\Product\ProductMatcherInterface;
use App\Service\Product\SupplierProductMatcher;
use App\Validator\UblExtensionsValidator;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * A foreign-currency invoice keeps one rate from the time it is issued: the last BNR rate
 * published before its tax date (Codul fiscal art. 290 alin. (2), Norme pct. 35 alin. (1)).
 */
class InvoiceExchangeRateTest extends TestCase
{
    private int $yearRequests = 0;

    /** Friday 6 March and Monday 9 March 2026 have a publication, the weekend has none. */
    private function rates(bool $online = true): ExchangeRateService
    {
        $client = new MockHttpClient(function (string $method, string $url) use ($online): MockResponse {
            if (!$online) {
                throw new TransportException('offline');
            }
            if (!str_contains($url, '/years/')) {
                throw new TransportException('only the yearly file answers');
            }
            ++$this->yearRequests;
            $cubes = str_contains($url, '2025')
                ? '<Cube date="2025-12-31"><Rate currency="EUR">5.0100</Rate></Cube>'
                : '<Cube date="2026-01-05"><Rate currency="EUR">5.0200</Rate></Cube>'
                    . '<Cube date="2026-03-06"><Rate currency="EUR">5.1000</Rate><Rate currency="HUF" multiplier="100">1.3000</Rate></Cube>'
                    . '<Cube date="2026-03-09"><Rate currency="EUR">5.2000</Rate><Rate currency="HUF" multiplier="100">1.3100</Rate></Cube>';

            return new MockResponse('<DataSet><Body>' . $cubes . '</Body></DataSet>');
        });
        $cache = new ArrayAdapter();

        return new ExchangeRateService($client, $cache, $cache, new NullLogger());
    }

    private function manager(ExchangeRateService $rates): InvoiceManager
    {
        $em = $this->createMock(EntityManager::class);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $fn) => $fn());
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnArgument(0);

        return new InvoiceManager(
            $this->createMock(InvoiceRepository::class),
            $em,
            $this->createMock(DocumentSeriesRepository::class),
            $this->createMock(ClientRepository::class),
            $this->createMock(ProductRepository::class),
            $this->createMock(StripeConnectAccountRepository::class),
            $this->createMock(MessageBusInterface::class),
            $this->createMock(AnafTokenResolver::class),
            $this->createMock(EuVatRateService::class),
            $this->createMock(UblExtensionsValidator::class),
            $this->createMock(SupplierProductMatcher::class),
            $dispatcher,
            $this->createMock(LicenseManager::class),
            $this->createMock(ProductMatcherInterface::class),
            $rates,
        );
    }

    private function draft(InvoiceManager $manager, array $data = []): Invoice
    {
        $company = (new Company())->setName('Firma Exemplu SRL')->setCif(111);
        $invoice = $manager->create($company, $data + [
            'issueDate' => '2026-03-09',
            'currency' => 'EUR',
            'lines' => [],
        ], new User());
        $invoice->setDocumentSeries((new DocumentSeries())->setPrefix('FCT')->setType('invoice'));

        return $invoice;
    }

    public function testRateValidOnADayIsTheLastOnePublishedBeforeIt(): void
    {
        $rates = $this->rates();

        $this->assertSame(5.1, $rates->getRateValidOn('EUR', new \DateTime('2026-03-09')), 'the rate published on 9 March is for 10 March');
        $this->assertSame(5.1, $rates->getRateValidOn('EUR', new \DateTime('2026-03-07')), 'weekend');
        $this->assertSame(5.2, $rates->getRateValidOn('EUR', new \DateTime('2026-03-10')));
        $this->assertEqualsWithDelta(0.013, $rates->getRateValidOn('HUF', new \DateTime('2026-03-09')), 1e-9, 'per unit, not per 100');
        $this->assertSame('2026-03-06', $rates->getRatesValidOn(new \DateTime('2026-03-09'))['date']);
        $this->assertSame(1, $this->yearRequests, 'one download serves every day of the year');
        $this->assertSame(5.01, $rates->getRateValidOn('EUR', new \DateTime('2026-01-03')), 'early January uses December');
    }

    public function testOfflineFallbackTakesOnlyDailyRatesPublishedBeforeTheDay(): void
    {
        $today = new \DateTimeImmutable('today');
        foreach ([['-1 day', 5.3], ['today', null]] as [$published, $expected]) {
            $cache = new ArrayAdapter();
            $client = new MockHttpClient(static function (string $method, string $url) use ($today, $published): MockResponse {
                if (!str_ends_with($url, 'nbrfxrates.xml')) {
                    throw new TransportException('offline');
                }

                return new MockResponse('<DataSet><Body><Cube date="' . $today->modify($published)->format('Y-m-d') . '"><Rate currency="EUR">5.3</Rate></Cube></Body></DataSet>');
            });
            $rates = new ExchangeRateService($client, $cache, $cache, new NullLogger());

            $this->assertSame($expected, $rates->getRateValidOn('EUR', $today), $published);
        }
    }

    public function testIssuingStoresTheRateOfTheIssueDate(): void
    {
        $manager = $this->manager($this->rates());
        $invoice = $this->draft($manager);
        $this->assertNull($invoice->getExchangeRate(), 'a draft has no fixed rate yet');

        $manager->issue($invoice, new User());

        $this->assertSame('5.1000', $invoice->getExchangeRate());
    }

    public function testAnEarlierTaxPointDateSetsTheRate(): void
    {
        $manager = $this->manager($this->rates());
        $earlier = $this->draft($manager, ['issueDate' => '2026-03-10', 'taxPointDate' => '2026-03-09']);
        $later = $this->draft($manager, ['issueDate' => '2026-03-09', 'taxPointDate' => '2026-03-10']);
        $manager->issue($earlier, new User());
        $manager->issue($later, new User());

        $this->assertSame('5.1000', $earlier->getExchangeRate());
        $this->assertSame('5.1000', $later->getExchangeRate(), 'invoiced before the delivery: the issue date counts');
    }

    public function testAnExplicitRateWins(): void
    {
        $manager = $this->manager($this->rates());
        $invoice = $this->draft($manager, ['exchangeRate' => '5.0500']);
        $manager->update($invoice, ['issueDate' => '2026-03-09', 'currency' => 'EUR', 'notes' => 'x'], new User());
        $manager->issue($invoice, new User());

        $this->assertSame('5.0500', $invoice->getExchangeRate());
    }

    public function testADraftDropsItsRateWhenDateOrCurrencyChanges(): void
    {
        $manager = $this->manager($this->rates());

        $moved = $this->draft($manager, ['exchangeRate' => '5.0500']);
        $manager->update($moved, ['issueDate' => '2026-03-10'], new User());
        $this->assertNull($moved->getExchangeRate());
        $manager->issue($moved, new User());
        $this->assertSame('5.2000', $moved->getExchangeRate());

        $changed = $this->draft($manager, ['exchangeRate' => '5.0500']);
        $manager->update($changed, ['currency' => 'HUF'], new User());
        $manager->issue($changed, new User());
        $this->assertSame('0.0130', $changed->getExchangeRate());

        $cleared = $this->draft($manager, ['exchangeRate' => '5.0500']);
        $manager->update($cleared, ['exchangeRate' => null], new User());
        $this->assertNull($cleared->getExchangeRate());
    }

    public function testEditingAnIssuedInvoiceNeverLeavesItWithoutARate(): void
    {
        $manager = $this->manager($this->rates());
        $invoice = $this->draft($manager);
        $manager->issue($invoice, new User());
        $manager->update($invoice, ['notes' => 'x'], new User());
        $this->assertSame('5.1000', $invoice->getExchangeRate());

        $manager->update($invoice, ['issueDate' => '2026-03-10'], new User());
        $this->assertSame('5.2000', $invoice->getExchangeRate());
    }

    public function testAReceivedInvoiceKeepsItsRate(): void
    {
        $manager = $this->manager($this->rates());
        $invoice = $this->draft($manager, ['exchangeRate' => '5.0500']);
        $invoice->setDirection(InvoiceDirection::INCOMING);
        $manager->update($invoice, ['issueDate' => '2026-03-10'], new User());

        $this->assertSame('5.0500', $invoice->getExchangeRate());
    }

    public function testAStornoTakesTheRateOfTheOriginal(): void
    {
        $manager = $this->manager($this->rates());
        $original = $this->draft($manager);
        $manager->issue($original, new User());
        $storno = $manager->createStorno($original, new User());
        $this->assertSame('5.1000', $storno->getExchangeRate());

        // an original issued before rates were stored: the rate of its own date
        $legacy = $this->draft($manager);
        $legacy->setStatus(DocumentStatus::ISSUED);
        $storno = $manager->createStorno($legacy, new User());
        $storno->setDocumentSeries((new DocumentSeries())->setPrefix('FCT')->setType('invoice'));
        $manager->issue($storno, new User());
        $this->assertSame('5.1000', $storno->getExchangeRate());
        $this->assertNull($legacy->getExchangeRate());
    }

    public function testRonInvoicesHaveNoRateAndAnOutageDoesNotBlockIssuing(): void
    {
        $manager = $this->manager($this->rates(online: false));
        $ron = $this->draft($manager, ['currency' => 'RON']);
        $eur = $this->draft($manager);
        $manager->issue($ron, new User());
        $manager->issue($eur, new User());

        $this->assertNull($ron->getExchangeRate());
        $this->assertNull($eur->getExchangeRate());
        $this->assertSame(DocumentStatus::ISSUED, $eur->getStatus());
    }
}
