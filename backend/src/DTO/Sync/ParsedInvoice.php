<?php

namespace App\DTO\Sync;

use App\Enum\DocumentType;

class ParsedInvoice
{
    /**
     * @param ParsedInvoiceLine[] $lines
     * @param ParsedAttachment[] $attachments
     */
    public function __construct(
        public readonly ?string $number = null,
        public readonly ?string $issueDate = null,
        public readonly ?string $dueDate = null,
        public readonly string $currency = 'RON',
        public readonly string $subtotal = '0.00',
        public readonly string $vatTotal = '0.00',
        public readonly string $total = '0.00',
        public readonly DocumentType $documentType = DocumentType::INVOICE,
        public readonly ?string $notes = null,
        public readonly ?string $paymentTerms = null,
        public readonly ?ParsedParty $seller = null,
        public readonly ?ParsedParty $buyer = null,
        public readonly array $lines = [],
        public readonly ?string $deliveryLocation = null,
        public readonly ?string $projectReference = null,
        public readonly array $attachments = [],
        public readonly ?array $ublExtensions = null,
        /** BT-12 ContractDocumentReference */
        public readonly ?string $contractReference = null,
        /** BT-115: what is left to pay. Differs from $total when an advance or a carried balance is declared. */
        public readonly ?string $payableAmount = null,
        /** BT-113: paid before the invoice was issued. */
        public readonly ?string $prepaidAmount = null,
        /** BT-81, UNCL 4461 (48 = card, 30 = credit transfer, 10 = cash). */
        public readonly ?string $paymentMeansCode = null,
        /** BT-111: the VAT in lei of a document issued in another currency. */
        public readonly ?string $vatTotalInLei = null,
    ) {}
}
