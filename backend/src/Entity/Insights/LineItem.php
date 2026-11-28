<?php

declare(strict_types=1);

namespace App\Entity\Insights;

use Doctrine\ORM\Mapping as ORM;

/**
 * One item a company buys or sells, as reports see it: the name every monthly variant of a line
 * description collapses to (see App\Util\LineItemKey). Lines point at it through
 * invoice_line.item_hash. Written with plain SQL by InsightsAggregator, never through the ORM.
 */
#[ORM\Entity]
#[ORM\Table(name: 'line_item')]
#[ORM\Index(name: 'idx_line_item_company_name', columns: ['company_id', 'name'])]
class LineItem
{
    #[ORM\Id]
    #[ORM\Column(length: 32, options: ['fixed' => true])]
    private string $hash;

    #[ORM\Column(length: 36, options: ['fixed' => true])]
    private string $companyId;

    /** 'out' for issued lines, 'in:<supplier tax id>' for received ones. */
    #[ORM\Column(length: 60)]
    private string $scope;

    #[ORM\Column(length: 20)]
    private string $unit = '';

    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;
}
