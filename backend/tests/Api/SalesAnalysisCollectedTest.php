<?php

namespace App\Tests\Api;

use App\Entity\Company;
use App\Entity\Invoice;
use App\Entity\Payment;
use App\Enum\DocumentStatus;
use App\Enum\InvoiceDirection;
use App\Service\Report\SalesAnalysisService;
use App\Tests\Support\FakeRates;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * "Collected in the period" counts the payments received in the period, partial ones included,
 * whatever the invoice's issue date. The data sits in 2032 so fixture invoices do not mix in.
 */
class SalesAnalysisCollectedTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Company $company;
    /** @var list<string> */
    private array $created = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $company = $this->em->getRepository(Company::class)->findOneBy([]);
        self::assertNotNull($company, 'fixtures must provide a company');
        $this->company = $company;
    }

    protected function tearDown(): void
    {
        if ($this->created !== []) {
            $this->em->clear();
            foreach ($this->em->getRepository(Invoice::class)->findBy(['id' => $this->created]) as $invoice) {
                $this->em->remove($invoice);
            }
            $this->em->flush();
        }
        parent::tearDown();
    }

    /** @param list<array{string, string}> $payments [date, amount] */
    private function invoice(string $date, string $subtotal, string $vat, array $payments = [], InvoiceDirection $dir = InvoiceDirection::OUTGOING, DocumentStatus $status = DocumentStatus::ISSUED): Invoice
    {
        $inv = new Invoice();
        $inv->setCompany($this->company);
        $inv->setDirection($dir);
        $inv->setStatus($status);
        $inv->setNumber('TEST-' . bin2hex(random_bytes(4)));
        $inv->setIssueDate(new \DateTime($date));
        $inv->setDueDate(new \DateTime($date . ' +30 days'));
        $inv->setCurrency('RON');
        $total = bcadd($subtotal, $vat, 2);
        $inv->setSubtotal($subtotal)->setVatTotal($vat)->setTotal($total);

        $paid = '0.00';
        foreach ($payments as [$payDate, $amount]) {
            $payment = new Payment();
            $payment->setCompany($this->company)->setAmount($amount)->setCurrency('RON')->setPaymentDate(new \DateTime($payDate));
            $inv->addPayment($payment);
            $paid = bcadd($paid, $amount, 2);
        }
        $inv->setAmountPaid($paid);
        if (bccomp($paid, $total, 2) >= 0) {
            $inv->setPaidAt(new \DateTimeImmutable($payments[array_key_last($payments)][0]));
        }

        $this->em->persist($inv);
        $this->em->flush();
        $this->created[] = $inv->getId()->toRfc4122();

        return $inv;
    }

    private function seed(): void
    {
        // Issued in January, paid in two parts: February (partial) and March.
        $this->invoice('2032-01-10', '100.00', '21.00', [['2032-02-05', '50.00'], ['2032-03-01', '71.00']]);
        // Issued the year before, paid in full in February.
        $this->invoice('2031-12-20', '200.00', '42.00', [['2032-02-10', '242.00']]);
        // Issued in February, not paid.
        $this->invoice('2032-02-15', '100.00', '0.00');
        // A draft and a supplier invoice paid in February never count.
        $this->invoice('2032-02-03', '10.00', '2.10', [['2032-02-04', '12.10']], InvoiceDirection::OUTGOING, DocumentStatus::DRAFT);
        $this->invoice('2032-02-03', '10.00', '2.10', [['2032-02-04', '12.10']], InvoiceDirection::INCOMING, DocumentStatus::VALIDATED);
        $this->em->clear();
        $this->company = $this->em->find(Company::class, $this->company->getId());
    }

    private function service(): SalesAnalysisService
    {
        return new SalesAnalysisService($this->em, FakeRates::of([]));
    }

    public function testCollectedCountsThePaymentsOfThePeriodPartialOnesIncluded(): void
    {
        $this->seed();

        $report = $this->service()->generate($this->company, '2032-02-01', '2032-02-29');
        $kpi = $report['kpiSummary'];

        // The invoiced side is unchanged: issued in the period.
        self::assertEqualsWithDelta(100.0, (float) $kpi['periodInvoiced']['total'], 0.001);
        self::assertSame(1, $kpi['periodInvoiced']['count']);

        // 50 (partial, January invoice) + 242 (December invoice).
        self::assertEqualsWithDelta(292.0, (float) $kpi['periodCollected']['total'], 0.001);
        self::assertSame(2, $kpi['periodCollected']['count']);
        self::assertSame(2, $kpi['periodCollected']['paymentCount']);
        // VAT share of each payment: 50 * 21 / 121 + 242 * 42 / 242.
        self::assertEqualsWithDelta(50.68, (float) $kpi['periodCollected']['vatTotal'], 0.01);
        self::assertEqualsWithDelta(241.32, (float) $kpi['periodCollected']['subtotal'], 0.01);

        self::assertCount(1, $report['monthlyRevenue']);
        self::assertSame('2032-02', $report['monthlyRevenue'][0]['month']);
        self::assertEqualsWithDelta(100.0, (float) $report['monthlyRevenue'][0]['invoiced'], 0.001);
        self::assertEqualsWithDelta(292.0, (float) $report['monthlyRevenue'][0]['collected'], 0.001);
    }

    public function testMonthlyCollectedFollowsThePaymentMonth(): void
    {
        $this->seed();

        $report = $this->service()->generate($this->company, '2032-01-01', '2032-03-31');

        self::assertEqualsWithDelta(363.0, (float) $report['kpiSummary']['periodCollected']['total'], 0.001);
        self::assertSame(2, $report['kpiSummary']['periodCollected']['count']);
        self::assertSame(3, $report['kpiSummary']['periodCollected']['paymentCount']);

        $months = array_column($report['monthlyRevenue'], null, 'month');
        self::assertSame(['2032-01', '2032-02', '2032-03'], array_keys($months));
        self::assertEqualsWithDelta(121.0, (float) $months['2032-01']['invoiced'], 0.001);
        self::assertEqualsWithDelta(0.0, (float) $months['2032-01']['collected'], 0.001);
        self::assertEqualsWithDelta(292.0, (float) $months['2032-02']['collected'], 0.001);
        // March has a payment and no invoice.
        self::assertEqualsWithDelta(0.0, (float) $months['2032-03']['invoiced'], 0.001);
        self::assertEqualsWithDelta(71.0, (float) $months['2032-03']['collected'], 0.001);
    }
}
