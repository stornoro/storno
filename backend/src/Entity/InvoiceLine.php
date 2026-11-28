<?php

namespace App\Entity;

use App\Entity\Traits\DocumentLineFieldsTrait;
use App\Repository\InvoiceLineRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: InvoiceLineRepository::class)]
#[ORM\Index(name: 'idx_invoice_line_item', columns: ['item_hash', 'period_from'])]
class InvoiceLine implements DocumentLineInterface
{
    use DocumentLineFieldsTrait;

    #[ORM\ManyToOne(inversedBy: 'lines')]
    #[ORM\JoinColumn(nullable: false)]
    private ?Invoice $invoice = null;

    /**
     * The item this line bills, whatever period its description carries (see App\Util\LineItemKey
     * and the line_item table). Set by InsightsListener when the line is written.
     */
    #[ORM\Column(length: 32, nullable: true, options: ['fixed' => true])]
    private ?string $itemHash = null;

    /** The billed period read from the description, when it names one. */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $periodFrom = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $periodTo = null;

    public function __construct()
    {
        $this->initId();
    }

    public function getInvoice(): ?Invoice
    {
        return $this->invoice;
    }

    public function setInvoice(?Invoice $invoice): static
    {
        $this->invoice = $invoice;

        return $this;
    }

    public function getItemHash(): ?string
    {
        return $this->itemHash;
    }

    public function getPeriodFrom(): ?\DateTimeImmutable
    {
        return $this->periodFrom;
    }

    public function getPeriodTo(): ?\DateTimeImmutable
    {
        return $this->periodTo;
    }

    /** @return bool whether anything changed */
    public function setItem(?string $itemHash, ?\DateTimeImmutable $periodFrom, ?\DateTimeImmutable $periodTo): bool
    {
        $same = $this->itemHash === $itemHash
            && $this->periodFrom?->format('Y-m-d') === $periodFrom?->format('Y-m-d')
            && $this->periodTo?->format('Y-m-d') === $periodTo?->format('Y-m-d');
        if ($same) {
            return false;
        }
        $this->itemHash = $itemHash;
        $this->periodFrom = $periodFrom;
        $this->periodTo = $periodTo;

        return true;
    }
}
