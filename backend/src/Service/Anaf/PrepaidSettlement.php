<?php

declare(strict_types=1);

namespace App\Service\Anaf;

use App\DTO\Sync\ParsedInvoice;
use App\Entity\Invoice;
use App\Entity\Payment;
use App\EventListener\IndividualPurchaseSettledListener;

/**
 * Turns the advance an e-Factura declares (PrepaidAmount, BT-113) into a payment on the invoice.
 *
 * It has to be a payment row and not only amountPaid: every later payment change recomputes
 * amountPaid from the rows, which would drop an advance kept on the invoice alone.
 */
final class PrepaidSettlement
{
    public const NOTE = 'Avans declarat pe factura (e-Factura)';

    /**
     * UNCL 4461 codes issuers use for an advance, mapped to the payment methods of the app.
     * Cash (10) is left as "other" on purpose: a cash payment enters the cash register, and that
     * book is not written from a supplier's document.
     */
    private const METHODS = [
        '30' => 'bank_transfer',
        '31' => 'bank_transfer',
        '42' => 'bank_transfer',
        '58' => 'bank_transfer',
        '48' => 'card',
        '54' => 'card',
        '55' => 'card',
    ];

    /**
     * The part of the declared advance that counts against the invoice: nothing for a credit
     * note or a zero document (they settle themselves), nothing for a negative "advance" (a
     * carried balance), and never more than the total.
     */
    public static function amount(string $total, ?string $prepaidAmount): string
    {
        if ($prepaidAmount === null || !is_numeric($prepaidAmount) || !is_numeric($total)) {
            return '0.00';
        }
        if (bccomp($total, '0', 2) <= 0 || bccomp($prepaidAmount, '0', 2) <= 0) {
            return '0.00';
        }

        return bccomp($prepaidAmount, $total, 2) > 0 ? bcadd($total, '0', 2) : bcadd($prepaidAmount, '0', 2);
    }

    /**
     * Records the advance on an invoice that has no payments yet. The invoice must already carry
     * its total, currency and issue date. Returns the payment, or null when there is no advance.
     */
    public static function apply(Invoice $invoice, ParsedInvoice $parsed): ?Payment
    {
        $amount = self::amount((string) $invoice->getTotal(), $parsed->prepaidAmount);
        if (bccomp($amount, '0', 2) <= 0) {
            return null;
        }
        // A person's purchases are kept settled in full by their own listener.
        if (IndividualPurchaseSettledListener::appliesTo($invoice)) {
            return null;
        }

        $method = self::METHODS[(string) $parsed->paymentMeansCode] ?? 'other';
        $issued = $invoice->getIssueDate();

        $payment = (new Payment())
            ->setCompany($invoice->getCompany())
            ->setAmount($amount)
            ->setCurrency($invoice->getCurrency())
            ->setPaymentMethod($method)
            ->setNotes(self::NOTE);
        if ($issued !== null) {
            $payment->setPaymentDate(\DateTime::createFromInterface($issued));
        }
        $invoice->addPayment($payment);

        $invoice->setAmountPaid($amount);
        if (bccomp($amount, (string) $invoice->getTotal(), 2) >= 0) {
            $invoice->setPaidAt($issued !== null ? \DateTimeImmutable::createFromInterface($issued) : new \DateTimeImmutable());
            $invoice->setPaymentMethod($method);
        } else {
            $invoice->setPaidAt(null);
        }

        return $payment;
    }
}
