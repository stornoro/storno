<?php

declare(strict_types=1);

namespace App\Entity\Insights;

use Doctrine\ORM\Mapping as ORM;

/**
 * What one client or supplier was invoiced in one month, in RON. A page that shows twelve months
 * of a partner reads twelve of these rows instead of adding up its invoices.
 *
 * party_id is the client or supplier uuid, '-' for invoices with no linked partner and '*' for
 * the whole company. Written with plain SQL by InsightsAggregator, never through the ORM.
 */
#[ORM\Entity]
#[ORM\Table(name: 'party_month_stats')]
#[ORM\Index(name: 'idx_party_month_company_net', columns: ['company_id', 'party_type', 'month', 'net_ron'])]
class PartyMonthStats
{
    #[ORM\Id]
    #[ORM\Column(length: 36, options: ['fixed' => true])]
    private string $companyId;

    /** 'client' (issued invoices) or 'supplier' (received invoices). */
    #[ORM\Id]
    #[ORM\Column(length: 10)]
    private string $partyType;

    #[ORM\Id]
    #[ORM\Column(length: 36)]
    private string $partyId;

    /** First day of the month, by issue date. */
    #[ORM\Id]
    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $month;

    #[ORM\Column]
    private int $invoiceCount = 0;

    #[ORM\Column(type: 'decimal', precision: 18, scale: 2)]
    private string $netRon = '0.00';

    #[ORM\Column(type: 'decimal', precision: 18, scale: 2)]
    private string $vatRon = '0.00';

    #[ORM\Column(type: 'decimal', precision: 18, scale: 2)]
    private string $totalRon = '0.00';

    /** Sum of days between due date and full payment, over the fully paid invoices of the month. */
    #[ORM\Column]
    private int $lateDaysSum = 0;

    #[ORM\Column]
    private int $lateCount = 0;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;
}
