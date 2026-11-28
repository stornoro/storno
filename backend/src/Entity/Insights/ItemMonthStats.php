<?php

declare(strict_types=1);

namespace App\Entity\Insights;

use Doctrine\ORM\Mapping as ORM;

/**
 * What was bought from a supplier or sold to a client of one item in one month. Feeds "what this
 * client buys", "largest purchases", the company's top items and the unit price history.
 *
 * Amounts are kept in the invoice currency (for unit prices) and in RON (for totals). party_id
 * is '-' when the invoice has no linked partner. Written with plain SQL by InsightsAggregator.
 */
#[ORM\Entity]
#[ORM\Table(name: 'item_month_stats')]
#[ORM\Index(name: 'idx_item_month_company_net', columns: ['company_id', 'party_type', 'month', 'net_ron'])]
#[ORM\Index(name: 'idx_item_month_item', columns: ['item_hash', 'month'])]
class ItemMonthStats
{
    #[ORM\Id]
    #[ORM\Column(length: 36, options: ['fixed' => true])]
    private string $companyId;

    #[ORM\Id]
    #[ORM\Column(length: 10)]
    private string $partyType;

    #[ORM\Id]
    #[ORM\Column(length: 36)]
    private string $partyId;

    #[ORM\Id]
    #[ORM\Column(length: 32, options: ['fixed' => true])]
    private string $itemHash;

    #[ORM\Id]
    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $month;

    #[ORM\Id]
    #[ORM\Column(length: 3)]
    private string $currency = 'RON';

    #[ORM\Column(type: 'decimal', precision: 18, scale: 4)]
    private string $quantity = '0.0000';

    #[ORM\Column(type: 'decimal', precision: 18, scale: 2)]
    private string $net = '0.00';

    #[ORM\Column(type: 'decimal', precision: 18, scale: 2)]
    private string $netRon = '0.00';

    #[ORM\Column]
    private int $lineCount = 0;

    #[ORM\Column]
    private int $invoiceCount = 0;
}
