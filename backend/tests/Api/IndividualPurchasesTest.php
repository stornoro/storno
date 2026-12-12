<?php

namespace App\Tests\Api;

use App\Entity\Company;
use App\Entity\Invoice;
use App\Enum\DocumentStatus;
use App\Enum\DocumentType;
use App\Enum\InvoiceDirection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/** A person (persoana fizica) never has an open received invoice: each one is settled when written. */
class IndividualPurchasesTest extends ApiTestCase
{
    public function testReceivedInvoiceOfAPersonIsSettledOnItsIssueDate(): void
    {
        $this->login();
        $person = $this->apiPost('/api/v1/companies', ['type' => 'individual', 'cnp' => '1800101400016', 'name' => 'POPESCU ION', 'city' => 'Sector 6', 'state' => 'Bucuresti']);
        if ($this->client->getResponse()->getStatusCode() === 409) {
            $list = $this->apiGet('/api/v1/companies');
            $person = array_values(array_filter($list['data'], fn ($c) => ($c['type'] ?? '') === 'individual'))[0];
        } elseif ($this->client->getResponse()->getStatusCode() === 402) {
            $this->markTestSkipped('plan limit');
        }

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $issued = new \DateTimeImmutable('2026-11-05');
        $received = $this->invoice($em->find(Company::class, Uuid::fromString($person['id'])), InvoiceDirection::INCOMING, $issued);
        $em->persist($received);
        $em->flush();

        $this->assertSame('121.00', $received->getAmountPaid());
        $this->assertSame('0.00', $received->getBalance());
        $this->assertSame('2026-11-05', $received->getPaidAt()?->format('Y-m-d'));

        // An edit of the total keeps it settled.
        $received->setTotal('242.00');
        $em->flush();
        $this->assertSame('242.00', $received->getAmountPaid());

        // A company's received invoice stays open.
        $companyInvoice = $this->invoice($em->find(Company::class, Uuid::fromString($this->getFirstCompanyId())), InvoiceDirection::INCOMING, $issued);
        $em->persist($companyInvoice);
        $em->flush();
        $this->assertSame('0.00', $companyInvoice->getAmountPaid());
        $this->assertNull($companyInvoice->getPaidAt());

        // the kernel was rebuilt by the request above, so look the rows up again
        $em = static::getContainer()->get(EntityManagerInterface::class);
        foreach ([$received->getId(), $companyInvoice->getId()] as $id) {
            $em->remove($em->find(Invoice::class, $id));
        }
        $em->flush();
        $this->apiDelete('/api/v1/companies/' . $person['id']);
    }

    private function invoice(Company $company, InvoiceDirection $direction, \DateTimeImmutable $issued): Invoice
    {
        return (new Invoice())
            ->setCompany($company)
            ->setDocumentType(DocumentType::INVOICE)
            ->setStatus(DocumentStatus::SYNCED)
            ->setDirection($direction)
            ->setNumber('PF' . substr(md5(uniqid('', true)), 0, 10))
            ->setIssueDate($issued)
            ->setDueDate($issued->modify('+10 days'))
            ->setCurrency('RON')
            ->setLanguage('ro')
            ->setSenderName('Furnizor Test SRL')
            ->setReceiverName($company->getName())
            ->setSubtotal('100.00')
            ->setVatTotal('21.00')
            ->setTotal('121.00');
    }
}
