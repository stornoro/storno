<?php

namespace App\Service\Anaf;

use App\DTO\Sync\ParsedAttachment;
use App\DTO\Sync\ParsedInvoice;
use App\DTO\Sync\ParsedInvoiceLine;
use App\DTO\Sync\ParsedParty;
use App\Enum\DocumentType;

class EFacturaXmlParser
{
    private const NS_CBC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';
    private const NS_CAC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';
    private const NS_INVOICE = 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2';
    private const NS_CREDIT_NOTE = 'urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2';

    public function parse(string $xml): ParsedInvoice
    {
        $doc = new \DOMDocument();
        $doc->loadXML($xml);

        $root = $doc->documentElement;
        $localName = $root->localName;

        $documentType = $localName === 'CreditNote' ? DocumentType::CREDIT_NOTE : DocumentType::INVOICE;
        $lineTag = $localName === 'CreditNote' ? 'CreditNoteLine' : 'InvoiceLine';

        $seller = $this->parseParty($root, 'AccountingSupplierParty');
        $buyer = $this->parseParty($root, 'AccountingCustomerParty');

        // Parse bank account from PaymentMeans and attach to seller
        if ($seller) {
            $paymentMeansEl = $this->getFirstElement($root, self::NS_CAC, 'PaymentMeans');
            if ($paymentMeansEl) {
                $payeeAccount = $this->getFirstElement($paymentMeansEl, self::NS_CAC, 'PayeeFinancialAccount');
                if ($payeeAccount) {
                    $iban = $this->getElementValue($payeeAccount, self::NS_CBC, 'ID');
                    $branchEl = $this->getFirstElement($payeeAccount, self::NS_CAC, 'FinancialInstitutionBranch');
                    $bankName = $branchEl ? $this->getElementValue($branchEl, self::NS_CBC, 'Name') : null;
                    if ($iban) {
                        $seller = new ParsedParty(
                            cif: $seller->cif,
                            name: $seller->name,
                            vatCode: $seller->vatCode,
                            registrationNumber: $seller->registrationNumber,
                            address: $seller->address,
                            city: $seller->city,
                            county: $seller->county,
                            country: $seller->country,
                            postalCode: $seller->postalCode,
                            phone: $seller->phone,
                            email: $seller->email,
                            bankAccount: $iban,
                            bankName: $bankName,
                        );
                    }
                }
            }
        }

        $lines = $this->repartitionVat($this->parseLines($root, $lineTag), $root);

        $monetaryTotal = $this->getFirstElement($root, self::NS_CAC, 'LegalMonetaryTotal');

        $subtotal = '0.00';
        $total = '0.00';
        $payableAmount = null;
        $prepaidAmount = null;
        if ($monetaryTotal) {
            $subtotal = $this->getElementValue($monetaryTotal, self::NS_CBC, 'TaxExclusiveAmount') ?? '0.00';
            $payableAmount = $this->numericOrNull($this->getElementValue($monetaryTotal, self::NS_CBC, 'PayableAmount'));
            $prepaidAmount = $this->numericOrNull($this->getElementValue($monetaryTotal, self::NS_CBC, 'PrepaidAmount'));
            $total = $this->invoiceTotal($monetaryTotal, $payableAmount);
        }

        $paymentMeansCode = null;
        $paymentMeans = $this->getFirstElement($root, self::NS_CAC, 'PaymentMeans');
        if ($paymentMeans) {
            $paymentMeansCode = $this->getElementValue($paymentMeans, self::NS_CBC, 'PaymentMeansCode');
        }

        $taxTotal = $this->getFirstElement($root, self::NS_CAC, 'TaxTotal');
        $vatTotal = '0.00';
        if ($taxTotal) {
            $vatTotal = $this->getElementValue($taxTotal, self::NS_CBC, 'TaxAmount') ?? '0.00';
        }

        $paymentTerms = null;
        $paymentTermsEl = $this->getFirstElement($root, self::NS_CAC, 'PaymentTerms');
        if ($paymentTermsEl) {
            $paymentTerms = $this->getElementValue($paymentTermsEl, self::NS_CBC, 'Note');
        }

        // Collect all Note elements (invoices often have multiple notes)
        $notes = $this->getAllElementValues($root, self::NS_CBC, 'Note');

        // BT-71: Delivery location
        $deliveryLocation = null;
        $deliveryEl = $this->getFirstElement($root, self::NS_CAC, 'Delivery');
        if ($deliveryEl) {
            $deliveryLocEl = $this->getFirstElement($deliveryEl, self::NS_CAC, 'DeliveryLocation');
            if ($deliveryLocEl) {
                $addressEl = $this->getFirstElement($deliveryLocEl, self::NS_CAC, 'Address');
                if ($addressEl) {
                    $parts = array_filter([
                        $this->getElementValue($addressEl, self::NS_CBC, 'StreetName'),
                        $this->getElementValue($addressEl, self::NS_CBC, 'CityName'),
                        $this->getElementValue($addressEl, self::NS_CBC, 'CountrySubentity'),
                    ]);
                    $deliveryLocation = implode(', ', $parts) ?: null;
                }
            }
            // Fallback: try DeliveryAddress directly under Delivery
            if (!$deliveryLocation) {
                $addressEl = $this->getFirstElement($deliveryEl, self::NS_CAC, 'DeliveryAddress');
                if ($addressEl) {
                    $parts = array_filter([
                        $this->getElementValue($addressEl, self::NS_CBC, 'StreetName'),
                        $this->getElementValue($addressEl, self::NS_CBC, 'CityName'),
                        $this->getElementValue($addressEl, self::NS_CBC, 'CountrySubentity'),
                    ]);
                    $deliveryLocation = implode(', ', $parts) ?: null;
                }
            }
        }

        // BT-11: Project reference
        $projectReference = null;
        $projectRefEl = $this->getFirstElement($root, self::NS_CAC, 'ProjectReference');
        if ($projectRefEl) {
            $projectReference = $this->getElementValue($projectRefEl, self::NS_CBC, 'ID');
        }

        // BT-12: Contract reference
        $contractReference = null;
        $contractRefEl = $this->getFirstElement($root, self::NS_CAC, 'ContractDocumentReference');
        if ($contractRefEl) {
            $contractReference = $this->getElementValue($contractRefEl, self::NS_CBC, 'ID');
        }

        // Attachments from AdditionalDocumentReference
        $attachments = $this->parseAttachments($root);

        // Parse UBL extensions
        $ublExtensions = $this->parseUblExtensions($root, $lineTag);

        return new ParsedInvoice(
            number: $this->getElementValue($root, self::NS_CBC, 'ID'),
            issueDate: $this->getElementValue($root, self::NS_CBC, 'IssueDate'),
            dueDate: $this->getElementValue($root, self::NS_CBC, 'DueDate'),
            currency: $this->getElementValue($root, self::NS_CBC, 'DocumentCurrencyCode') ?? 'RON',
            subtotal: $subtotal,
            vatTotal: $vatTotal,
            total: $total,
            documentType: $documentType,
            notes: $notes ? implode("\n", $notes) : null,
            paymentTerms: $paymentTerms,
            seller: $seller,
            buyer: $buyer,
            lines: $lines,
            deliveryLocation: $deliveryLocation,
            projectReference: $projectReference,
            attachments: $attachments,
            ublExtensions: $ublExtensions['document'] ?? null,
            contractReference: $contractReference,
            payableAmount: $payableAmount,
            prepaidAmount: $prepaidAmount,
            paymentMeansCode: $paymentMeansCode,
            vatTotalInLei: $this->vatTotalInLei($root),
        );
    }

    private function parseParty(\DOMElement $root, string $accountingPartyTag): ?ParsedParty
    {
        $accountingParty = $this->getFirstElement($root, self::NS_CAC, $accountingPartyTag);
        if (!$accountingParty) {
            return null;
        }

        $party = $this->getFirstElement($accountingParty, self::NS_CAC, 'Party');
        if (!$party) {
            return null;
        }

        // Party name
        $partyNameEl = $this->getFirstElement($party, self::NS_CAC, 'PartyName');
        $name = $partyNameEl ? $this->getElementValue($partyNameEl, self::NS_CBC, 'Name') : null;

        // CIF from PartyTaxScheme/CompanyID (primary source)
        $cif = null;
        $vatCode = null;
        $taxSchemeEl = $this->getFirstElement($party, self::NS_CAC, 'PartyTaxScheme');
        if ($taxSchemeEl) {
            $vatCode = $this->getElementValue($taxSchemeEl, self::NS_CBC, 'CompanyID');
            $cif = $vatCode;
        }

        $partyIdEl = $this->getFirstElement($party, self::NS_CAC, 'PartyIdentification');
        $partyId = $partyIdEl ? $this->getElementValue($partyIdEl, self::NS_CBC, 'ID') : null;

        $legalEl = $this->getFirstElement($party, self::NS_CAC, 'PartyLegalEntity');
        $legalId = $legalEl ? $this->getElementValue($legalEl, self::NS_CBC, 'CompanyID') : null;
        $legalForm = $legalEl ? $this->getElementValue($legalEl, self::NS_CBC, 'CompanyLegalForm') : null;
        if ($legalEl && !$name) {
            $name = $this->getElementValue($legalEl, self::NS_CBC, 'RegistrationName');
        }

        // A party not registered for VAT has no PartyTaxScheme. Its fiscal code is then the legal
        // registration identifier (PartyLegalEntity/CompanyID), and PartyIdentification/ID often
        // holds the trade register number. Whichever of the two reads as a fiscal code wins;
        // PartyIdentification stays the last resort, as before.
        if (!$cif) {
            $cif = match (true) {
                self::looksLikeFiscalCode($legalId) => $legalId,
                self::looksLikeFiscalCode($partyId) => $partyId,
                default => $partyId ?: $legalId,
            };
        }

        // Registration number: the value written like a trade register number, wherever the
        // issuer put it. Otherwise the legal identifier, unless that is the fiscal code again.
        $regNumber = null;
        foreach ([$legalId, $partyId, $legalForm] as $candidate) {
            if (self::looksLikeTradeRegisterNumber($candidate)) {
                $regNumber = trim((string) $candidate);
                break;
            }
        }
        if ($regNumber === null && $legalId && self::fiscalDigits($legalId) !== self::fiscalDigits($cif)) {
            $regNumber = $legalId;
        }

        // Postal address
        $address = null;
        $city = null;
        $county = null;
        $country = 'RO';
        $postalCode = null;
        $postalEl = $this->getFirstElement($party, self::NS_CAC, 'PostalAddress');
        if ($postalEl) {
            $address = $this->getElementValue($postalEl, self::NS_CBC, 'StreetName');
            $city = $this->getElementValue($postalEl, self::NS_CBC, 'CityName');
            $rawCounty = $this->getElementValue($postalEl, self::NS_CBC, 'CountrySubentity');
            $county = $rawCounty ? $this->normalizeCounty($rawCounty) : null;
            $postalCode = $this->getElementValue($postalEl, self::NS_CBC, 'PostalZone');

            $countryEl = $this->getFirstElement($postalEl, self::NS_CAC, 'Country');
            if ($countryEl) {
                $country = $this->getElementValue($countryEl, self::NS_CBC, 'IdentificationCode') ?? 'RO';
            }
        }

        // Contact
        $phone = null;
        $email = null;
        $contactEl = $this->getFirstElement($party, self::NS_CAC, 'Contact');
        if ($contactEl) {
            $phone = $this->getElementValue($contactEl, self::NS_CBC, 'Telephone');
            $email = $this->getElementValue($contactEl, self::NS_CBC, 'ElectronicMail');
        }

        // Clean CIF — strip RO prefix for numeric-only storage
        $cleanCif = $cif;
        if ($cleanCif && preg_match('/^RO(\d+)$/i', $cleanCif, $m)) {
            $cleanCif = $m[1];
        }

        return new ParsedParty(
            cif: $cleanCif,
            name: $name,
            vatCode: $vatCode,
            registrationNumber: $regNumber,
            address: $address,
            city: $city,
            county: $county,
            country: $country,
            postalCode: $postalCode,
            phone: $phone,
            email: $email,
        );
    }

    /** A Romanian CUI (2 to 10 digits, with or without RO) or a CNP (13 digits). */
    private static function looksLikeFiscalCode(?string $value): bool
    {
        return $value !== null && preg_match('/^(RO)?\s*(\d{2,10}|\d{13})$/i', trim($value)) === 1;
    }

    /** J40/1234/2020 and the like, or the 2024 format J2024012345678. */
    private static function looksLikeTradeRegisterNumber(?string $value): bool
    {
        return $value !== null
            && preg_match('/^[JFC]\s*(\d{1,2}\s*\/\s*\d+\s*\/\s*\d{4}|\d{10,14})$/i', trim($value)) === 1;
    }

    /** Digits of a fiscal code, so that RO123 and 123 compare equal. */
    private static function fiscalDigits(?string $value): string
    {
        return preg_replace('/\D/', '', (string) $value);
    }

    /**
     * @return ParsedInvoiceLine[]
     */
    private function parseLines(\DOMElement $root, string $lineTag): array
    {
        $lines = [];
        $lineElements = $root->getElementsByTagNameNS(self::NS_CAC, $lineTag);

        foreach ($lineElements as $lineEl) {
            $description = '';
            $itemEl = $this->getFirstElement($lineEl, self::NS_CAC, 'Item');
            if ($itemEl) {
                $description = $this->getElementValue($itemEl, self::NS_CBC, 'Name') ?? '';
                if (!$description) {
                    $description = $this->getElementValue($itemEl, self::NS_CBC, 'Description') ?? '';
                }
            }

            $quantity = $this->getElementValue($lineEl, self::NS_CBC, 'InvoicedQuantity')
                ?? $this->getElementValue($lineEl, self::NS_CBC, 'CreditedQuantity')
                ?? '1';

            $unitOfMeasure = 'buc';
            $qtyNodes = $lineEl->getElementsByTagNameNS(self::NS_CBC, 'InvoicedQuantity');
            if ($qtyNodes->length === 0) {
                $qtyNodes = $lineEl->getElementsByTagNameNS(self::NS_CBC, 'CreditedQuantity');
            }
            if ($qtyNodes->length > 0) {
                $unitOfMeasure = $qtyNodes->item(0)->getAttribute('unitCode') ?: 'buc';
            }

            $unitPrice = '0.00';
            $priceEl = $this->getFirstElement($lineEl, self::NS_CAC, 'Price');
            if ($priceEl) {
                $unitPrice = $this->getElementValue($priceEl, self::NS_CBC, 'PriceAmount') ?? '0.00';
            }

            $vatRate = '21.00';
            $vatCategoryCode = 'S';
            if ($itemEl) {
                $taxCatEl = $this->getFirstElement($itemEl, self::NS_CAC, 'ClassifiedTaxCategory');
                if ($taxCatEl) {
                    $vatRate = $this->getElementValue($taxCatEl, self::NS_CBC, 'Percent') ?? '21.00';
                    $vatCategoryCode = $this->getElementValue($taxCatEl, self::NS_CBC, 'ID') ?? 'S';
                }
            }

            $lineTotal = $this->getElementValue($lineEl, self::NS_CBC, 'LineExtensionAmount') ?? '0.00';

            // Calculate VAT amount for line
            $vatAmount = bcmul($lineTotal, bcdiv($vatRate, '100', 6), 2);

            // Parse line-level UBL extensions
            $lineUblExtensions = $this->parseLineUblExtensions($lineEl);

            // Item identifiers (BT-155/156/157): the keys the supplier will reuse on the next invoice
            $barcode = $sellerItemCode = $buyerItemCode = null;
            if ($itemEl) {
                $stdEl = $this->getFirstElement($itemEl, self::NS_CAC, 'StandardItemIdentification');
                $barcode = $stdEl ? $this->cleanIdentifier($this->getElementValue($stdEl, self::NS_CBC, 'ID')) : null;
                $sellEl = $this->getFirstElement($itemEl, self::NS_CAC, 'SellersItemIdentification');
                $sellerItemCode = $sellEl ? $this->cleanIdentifier($this->getElementValue($sellEl, self::NS_CBC, 'ID')) : null;
                $buyEl = $this->getFirstElement($itemEl, self::NS_CAC, 'BuyersItemIdentification');
                $buyerItemCode = $buyEl ? $this->cleanIdentifier($this->getElementValue($buyEl, self::NS_CBC, 'ID')) : null;
            }
            $lines[] = new ParsedInvoiceLine(
                description: $description,
                quantity: $quantity,
                unitOfMeasure: $unitOfMeasure,
                unitPrice: $unitPrice,
                vatRate: $vatRate,
                vatCategoryCode: $vatCategoryCode,
                vatAmount: $vatAmount,
                lineTotal: $lineTotal,
                ublExtensions: $lineUblExtensions,
                barcode: $barcode,
                sellerItemCode: $sellerItemCode,
                buyerItemCode: $buyerItemCode,
            );
        }

        return $lines;
    }

    /**
     * The value of the document: TaxInclusiveAmount (BT-112) plus the rounding the issuer applied
     * (BT-114). PayableAmount (BT-115) is what is left to pay after an advance, or with a carried
     * balance on top, so it is only the fallback for a document that states nothing else.
     */
    private function invoiceTotal(\DOMElement $monetaryTotal, ?string $payableAmount): string
    {
        $taxInclusive = $this->numericOrNull($this->getElementValue($monetaryTotal, self::NS_CBC, 'TaxInclusiveAmount'));
        if ($taxInclusive === null) {
            return $payableAmount ?? '0.00';
        }
        $rounding = $this->numericOrNull($this->getElementValue($monetaryTotal, self::NS_CBC, 'PayableRoundingAmount'));

        return $rounding === null ? $taxInclusive : bcadd($taxInclusive, $rounding, 2);
    }

    /** The TaxTotal in RON next to the one in the document currency, which a foreign currency invoice must carry (BR-53). */
    private function vatTotalInLei(\DOMElement $root): ?string
    {
        if (strtoupper($this->getElementValue($root, self::NS_CBC, 'DocumentCurrencyCode') ?? 'RON') === 'RON') {
            return null;
        }
        foreach ($root->childNodes as $node) {
            if (!$node instanceof \DOMElement || $node->localName !== 'TaxTotal') {
                continue;
            }
            $amount = $this->getFirstElement($node, self::NS_CBC, 'TaxAmount');
            if ($amount !== null && strtoupper($amount->getAttribute('currencyID')) === 'RON') {
                return $this->numericOrNull($amount->textContent);
            }
        }

        return null;
    }

    private function numericOrNull(?string $value): ?string
    {
        $value = $value === null ? '' : trim($value);

        return is_numeric($value) ? $value : null;
    }

    /** Max. absolute difference (document currency) between the lines' VAT and the TaxSubtotal that is treated as rounding. */
    public const VAT_ROUNDING_TOLERANCE = '3.00';

    /**
     * Line VAT is recomputed from LineExtensionAmount × rate, so the sum can differ by a few
     * bani from the issuer's TaxSubtotal (issuers round per document, per line or per unit).
     * When the gap for a category+rate is below VAT_ROUNDING_TOLERANCE the difference is put
     * on the largest line of that group, so the lines add up to the declared VAT; a larger gap
     * is left alone (it is a real inconsistency the user should see).
     *
     * @param ParsedInvoiceLine[] $lines
     * @return ParsedInvoiceLine[]
     */
    private function repartitionVat(array $lines, \DOMElement $root): array
    {
        $taxTotal = $this->getFirstElement($root, self::NS_CAC, 'TaxTotal');
        if (!$taxTotal || $lines === []) {
            return $lines;
        }

        $declared = [];
        foreach ($taxTotal->getElementsByTagNameNS(self::NS_CAC, 'TaxSubtotal') as $sub) {
            $cat = $this->getFirstElement($sub, self::NS_CAC, 'TaxCategory');
            if (!$cat) {
                continue;
            }
            $key = ($this->getElementValue($cat, self::NS_CBC, 'ID') ?? 'S') . '|' . $this->normalizeRate($this->getElementValue($cat, self::NS_CBC, 'Percent') ?? '0');
            $declared[$key] = bcadd($declared[$key] ?? '0.00', $this->getElementValue($sub, self::NS_CBC, 'TaxAmount') ?? '0.00', 2);
        }

        $groups = [];
        foreach ($lines as $i => $line) {
            $groups[$line->vatCategoryCode . '|' . $this->normalizeRate($line->vatRate)][] = $i;
        }

        foreach ($groups as $key => $indexes) {
            if (!isset($declared[$key])) {
                continue;
            }
            $computed = '0.00';
            foreach ($indexes as $i) {
                $computed = bcadd($computed, $lines[$i]->vatAmount, 2);
            }
            $diff = bcsub($declared[$key], $computed, 2);
            if (bccomp($diff, '0.00', 2) === 0 || bccomp(self::absDecimal($diff), self::VAT_ROUNDING_TOLERANCE, 2) >= 0) {
                continue;
            }
            // Largest line (by absolute net amount) absorbs the rounding difference
            $largest = $indexes[0];
            foreach ($indexes as $i) {
                if (bccomp(self::absDecimal($lines[$i]->lineTotal), self::absDecimal($lines[$largest]->lineTotal), 2) > 0) {
                    $largest = $i;
                }
            }
            $lines[$largest] = $lines[$largest]->withVatAmount(bcadd($lines[$largest]->vatAmount, $diff, 2));
        }

        return array_values($lines);
    }

    private function normalizeRate(string $rate): string
    {
        return number_format((float) $rate, 2, '.', '');
    }

    private static function absDecimal(string $value): string
    {
        return str_starts_with($value, '-') ? substr($value, 1) : $value;
    }

    private function cleanIdentifier(?string $value): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : mb_substr($value, 0, 100);
    }

    private function getFirstElement(\DOMElement $parent, string $ns, string $localName): ?\DOMElement
    {
        $nodes = $parent->getElementsByTagNameNS($ns, $localName);
        if ($nodes->length === 0) {
            return null;
        }

        $el = $nodes->item(0);
        return $el instanceof \DOMElement ? $el : null;
    }

    private function getElementValue(\DOMElement $parent, string $ns, string $localName): ?string
    {
        $el = $this->getFirstElement($parent, $ns, $localName);
        if (!$el) {
            return null;
        }

        $value = trim($el->textContent);
        return $value !== '' ? $value : null;
    }

    /**
     * @return ParsedAttachment[]
     */
    private function parseAttachments(\DOMElement $root): array
    {
        $attachments = [];
        $docRefs = $root->getElementsByTagNameNS(self::NS_CAC, 'AdditionalDocumentReference');

        foreach ($docRefs as $docRef) {
            if (!$docRef instanceof \DOMElement) {
                continue;
            }

            $attachmentEl = $this->getFirstElement($docRef, self::NS_CAC, 'Attachment');
            if (!$attachmentEl) {
                continue;
            }

            $embeddedDoc = $this->getFirstElement($attachmentEl, self::NS_CBC, 'EmbeddedDocumentBinaryObject');
            if (!$embeddedDoc) {
                continue;
            }

            $content = trim($embeddedDoc->textContent);
            if ($content === '') {
                continue;
            }

            $filename = $embeddedDoc->getAttribute('filename') ?: null;
            $mimeType = $embeddedDoc->getAttribute('mimeCode') ?: 'application/octet-stream';
            $description = $this->getElementValue($docRef, self::NS_CBC, 'DocumentDescription');

            $attachments[] = new ParsedAttachment(
                filename: $filename,
                mimeType: $mimeType,
                description: $description,
                content: $content,
            );
        }

        return $attachments;
    }

    /**
     * Normalize county values from UBL XML to ISO 3166-2:RO codes (e.g. "RO-AB" → "AB", "Alba" → "AB").
     * Returns the ISO code for storage — the rest of the system uses codes consistently.
     */
    private function normalizeCounty(string $value): string
    {
        // Valid ISO codes
        static $validCodes = [
            'AB', 'AG', 'AR', 'B', 'BC', 'BH', 'BN', 'BR', 'BT', 'BV', 'BZ',
            'CJ', 'CL', 'CS', 'CT', 'CV', 'DB', 'DJ', 'GJ', 'GL', 'GR',
            'HD', 'HR', 'IF', 'IL', 'IS', 'MH', 'MM', 'MS', 'NT', 'OT',
            'PH', 'SB', 'SJ', 'SM', 'SV', 'TL', 'TM', 'TR', 'VL', 'VN', 'VS',
        ];

        // Reverse map: full name → ISO code
        static $nameToCode = [
            'ALBA' => 'AB', 'ARGES' => 'AG', 'ARAD' => 'AR', 'BUCURESTI' => 'B',
            'BACAU' => 'BC', 'BIHOR' => 'BH', 'BISTRITA-NASAUD' => 'BN',
            'BRAILA' => 'BR', 'BOTOSANI' => 'BT', 'BRASOV' => 'BV', 'BUZAU' => 'BZ',
            'CLUJ' => 'CJ', 'CALARASI' => 'CL', 'CARAS-SEVERIN' => 'CS',
            'CONSTANTA' => 'CT', 'COVASNA' => 'CV', 'DAMBOVITA' => 'DB', 'DOLJ' => 'DJ',
            'GORJ' => 'GJ', 'GALATI' => 'GL', 'GIURGIU' => 'GR',
            'HUNEDOARA' => 'HD', 'HARGHITA' => 'HR', 'ILFOV' => 'IF',
            'IALOMITA' => 'IL', 'IASI' => 'IS', 'MEHEDINTI' => 'MH',
            'MARAMURES' => 'MM', 'MURES' => 'MS', 'NEAMT' => 'NT', 'OLT' => 'OT',
            'PRAHOVA' => 'PH', 'SIBIU' => 'SB', 'SALAJ' => 'SJ', 'SATU MARE' => 'SM',
            'SUCEAVA' => 'SV', 'TULCEA' => 'TL', 'TIMIS' => 'TM',
            'TELEORMAN' => 'TR', 'VALCEA' => 'VL', 'VRANCEA' => 'VN', 'VASLUI' => 'VS',
        ];

        // Strip "RO-" prefix if present
        $code = strtoupper(trim($value));
        if (str_starts_with($code, 'RO-')) {
            $code = substr($code, 3);
        }

        // Already a valid ISO code
        if (in_array($code, $validCodes, true)) {
            return $code;
        }

        // Full name → ISO code
        return $nameToCode[$code] ?? $value;
    }

    /**
     * Parse UBL extensions from the XML for both document and line levels.
     *
     * @return array{document: ?array, lines: array<int, ?array>}
     */
    private function parseUblExtensions(\DOMElement $root, string $lineTag): array
    {
        $docExtensions = [];

        // Document-level InvoicePeriod
        $periodEl = $this->getFirstElement($root, self::NS_CAC, 'InvoicePeriod');
        if ($periodEl) {
            $period = [];
            $startDate = $this->getElementValue($periodEl, self::NS_CBC, 'StartDate');
            $endDate = $this->getElementValue($periodEl, self::NS_CBC, 'EndDate');
            $descCode = $this->getElementValue($periodEl, self::NS_CBC, 'DescriptionCode');
            if ($startDate) $period['startDate'] = $startDate;
            if ($endDate) $period['endDate'] = $endDate;
            if ($descCode) $period['descriptionCode'] = $descCode;
            if ($period) {
                $docExtensions['invoicePeriod'] = $period;
            }
        }

        // Document-level Delivery (structured)
        $deliveryEl = $this->getFirstElement($root, self::NS_CAC, 'Delivery');
        if ($deliveryEl) {
            $delivery = [];
            $actualDate = $this->getElementValue($deliveryEl, self::NS_CBC, 'ActualDeliveryDate');
            if ($actualDate) {
                $delivery['actualDeliveryDate'] = $actualDate;
            }
            $deliveryLocEl = $this->getFirstElement($deliveryEl, self::NS_CAC, 'DeliveryLocation');
            if ($deliveryLocEl) {
                $addressEl = $this->getFirstElement($deliveryLocEl, self::NS_CAC, 'Address');
                if ($addressEl) {
                    $addr = [];
                    $street = $this->getElementValue($addressEl, self::NS_CBC, 'StreetName');
                    $city = $this->getElementValue($addressEl, self::NS_CBC, 'CityName');
                    $subentity = $this->getElementValue($addressEl, self::NS_CBC, 'CountrySubentity');
                    $postalZone = $this->getElementValue($addressEl, self::NS_CBC, 'PostalZone');
                    $countryEl = $this->getFirstElement($addressEl, self::NS_CAC, 'Country');
                    $countryCode = $countryEl ? $this->getElementValue($countryEl, self::NS_CBC, 'IdentificationCode') : null;

                    if ($street) $addr['streetName'] = $street;
                    if ($city) $addr['cityName'] = $city;
                    if ($subentity) $addr['countrySubentity'] = $subentity;
                    if ($postalZone) $addr['postalZone'] = $postalZone;
                    if ($countryCode) $addr['countryCode'] = $countryCode;
                    if ($addr) {
                        $delivery['deliveryAddress'] = $addr;
                    }
                }
            }
            if ($delivery) {
                $docExtensions['delivery'] = $delivery;
            }
        }

        // Document-level AllowanceCharge
        $acElements = $root->getElementsByTagNameNS(self::NS_CAC, 'AllowanceCharge');
        $docAllowanceCharges = [];
        foreach ($acElements as $acEl) {
            if (!$acEl instanceof \DOMElement) continue;
            // Only process direct children of root (document-level), not line-level
            if ($acEl->parentNode !== $root) continue;

            $chargeIndicator = $this->getElementValue($acEl, self::NS_CBC, 'ChargeIndicator');
            $amount = $this->getElementValue($acEl, self::NS_CBC, 'Amount');
            if ($amount === null) continue;

            $ac = [
                'chargeIndicator' => $chargeIndicator === 'true',
                'amount' => $amount,
            ];

            $reasonCode = $this->getElementValue($acEl, self::NS_CBC, 'AllowanceChargeReasonCode');
            $reason = $this->getElementValue($acEl, self::NS_CBC, 'AllowanceChargeReason');
            $multiplier = $this->getElementValue($acEl, self::NS_CBC, 'MultiplierFactorNumeric');
            $baseAmount = $this->getElementValue($acEl, self::NS_CBC, 'BaseAmount');

            if ($reasonCode) $ac['reasonCode'] = $reasonCode;
            if ($reason) $ac['reason'] = $reason;
            if ($multiplier) $ac['multiplierFactorNumeric'] = $multiplier;
            if ($baseAmount) $ac['baseAmount'] = $baseAmount;

            // TaxCategory
            $taxCatEl = $this->getFirstElement($acEl, self::NS_CAC, 'TaxCategory');
            if ($taxCatEl) {
                $catId = $this->getElementValue($taxCatEl, self::NS_CBC, 'ID');
                $catPercent = $this->getElementValue($taxCatEl, self::NS_CBC, 'Percent');
                if ($catId) $ac['taxCategoryCode'] = $catId;
                if ($catPercent) $ac['taxRate'] = $catPercent;
            }

            $docAllowanceCharges[] = $ac;
        }
        if ($docAllowanceCharges) {
            $docExtensions['allowanceCharges'] = $docAllowanceCharges;
        }

        // PrepaidAmount from LegalMonetaryTotal
        $monetaryTotal = $this->getFirstElement($root, self::NS_CAC, 'LegalMonetaryTotal');
        if ($monetaryTotal) {
            $prepaid = $this->getElementValue($monetaryTotal, self::NS_CBC, 'PrepaidAmount');
            if ($prepaid && bccomp($prepaid, '0.00', 2) !== 0) {
                $docExtensions['prepaidAmount'] = $prepaid;
            }
        }

        // AdditionalDocumentReferences (excluding DocumentTypeCode=130 which is invoicedObjectIdentifier, and excluding those with attachments)
        $docRefs = $root->getElementsByTagNameNS(self::NS_CAC, 'AdditionalDocumentReference');
        $additionalRefs = [];
        foreach ($docRefs as $docRef) {
            if (!$docRef instanceof \DOMElement) continue;

            // Skip if it has an Attachment (those are parsed separately)
            $attachmentEl = $this->getFirstElement($docRef, self::NS_CAC, 'Attachment');
            if ($attachmentEl) continue;

            $refId = $this->getElementValue($docRef, self::NS_CBC, 'ID');
            if (!$refId) continue;

            $typeCode = $this->getElementValue($docRef, self::NS_CBC, 'DocumentTypeCode');
            // Skip DocumentTypeCode=130 (already mapped to invoicedObjectIdentifier)
            if ($typeCode === '130') continue;

            $ref = ['id' => $refId];
            if ($typeCode) $ref['documentTypeCode'] = $typeCode;
            $desc = $this->getElementValue($docRef, self::NS_CBC, 'DocumentDescription');
            if ($desc) $ref['documentDescription'] = $desc;

            $additionalRefs[] = $ref;
        }
        if ($additionalRefs) {
            $docExtensions['additionalDocumentReferences'] = $additionalRefs;
        }

        // Line-level extensions are parsed inside parseLines via parsedLine->ublExtensions
        return [
            'document' => $docExtensions ?: null,
            'lines' => [], // Line extensions handled in parseLines
        ];
    }

    /**
     * Parse line-level UBL extensions from an InvoiceLine/CreditNoteLine element.
     */
    private function parseLineUblExtensions(\DOMElement $lineEl): ?array
    {
        $ext = [];

        // InvoicePeriod on line
        $periodEl = $this->getFirstElement($lineEl, self::NS_CAC, 'InvoicePeriod');
        if ($periodEl) {
            $period = [];
            $startDate = $this->getElementValue($periodEl, self::NS_CBC, 'StartDate');
            $endDate = $this->getElementValue($periodEl, self::NS_CBC, 'EndDate');
            if ($startDate) $period['startDate'] = $startDate;
            if ($endDate) $period['endDate'] = $endDate;
            if ($period) {
                $ext['invoicePeriod'] = $period;
            }
        }

        // AllowanceCharge on line
        $acElements = $lineEl->getElementsByTagNameNS(self::NS_CAC, 'AllowanceCharge');
        $lineAcs = [];
        foreach ($acElements as $acEl) {
            if (!$acEl instanceof \DOMElement) continue;
            if ($acEl->parentNode !== $lineEl) continue;

            $chargeIndicator = $this->getElementValue($acEl, self::NS_CBC, 'ChargeIndicator');
            $amount = $this->getElementValue($acEl, self::NS_CBC, 'Amount');
            if ($amount === null) continue;

            $ac = [
                'chargeIndicator' => $chargeIndicator === 'true',
                'amount' => $amount,
            ];
            $reasonCode = $this->getElementValue($acEl, self::NS_CBC, 'AllowanceChargeReasonCode');
            $reason = $this->getElementValue($acEl, self::NS_CBC, 'AllowanceChargeReason');
            $multiplier = $this->getElementValue($acEl, self::NS_CBC, 'MultiplierFactorNumeric');
            $baseAmount = $this->getElementValue($acEl, self::NS_CBC, 'BaseAmount');
            if ($reasonCode) $ac['reasonCode'] = $reasonCode;
            if ($reason) $ac['reason'] = $reason;
            if ($multiplier) $ac['multiplierFactorNumeric'] = $multiplier;
            if ($baseAmount) $ac['baseAmount'] = $baseAmount;

            $lineAcs[] = $ac;
        }
        if ($lineAcs) {
            $ext['allowanceCharges'] = $lineAcs;
        }

        // AdditionalItemProperty inside Item
        $itemEl = $this->getFirstElement($lineEl, self::NS_CAC, 'Item');
        if ($itemEl) {
            $propElements = $itemEl->getElementsByTagNameNS(self::NS_CAC, 'AdditionalItemProperty');
            $props = [];
            foreach ($propElements as $propEl) {
                if (!$propEl instanceof \DOMElement) continue;
                $name = $this->getElementValue($propEl, self::NS_CBC, 'Name');
                $value = $this->getElementValue($propEl, self::NS_CBC, 'Value');
                if ($name && $value !== null) {
                    $props[] = ['name' => $name, 'value' => $value];
                }
            }
            if ($props) {
                $ext['additionalItemProperties'] = $props;
            }

            // OriginCountry inside Item
            $originEl = $this->getFirstElement($itemEl, self::NS_CAC, 'OriginCountry');
            if ($originEl) {
                $code = $this->getElementValue($originEl, self::NS_CBC, 'IdentificationCode');
                if ($code) {
                    $ext['originCountry'] = $code;
                }
            }
        }

        return $ext ?: null;
    }

    /**
     * @return string[] All non-empty text values for direct child elements matching the given name.
     */
    private function getAllElementValues(\DOMElement $parent, string $ns, string $localName): array
    {
        $values = [];
        foreach ($parent->childNodes as $node) {
            if ($node instanceof \DOMElement && $node->localName === $localName && $node->namespaceURI === $ns) {
                $value = trim($node->textContent);
                if ($value !== '') {
                    $values[] = $value;
                }
            }
        }

        return $values;
    }
}
