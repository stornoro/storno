<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A product code number taken by ProductAutoCoder. The primary key makes taking a number atomic
 * across processes: a second insert of the same code fails and the coder moves to the next one.
 * Rows are never deleted, so a number is never handed out twice. Written with plain SQL.
 */
#[ORM\Entity]
#[ORM\Table(name: 'product_code_claim')]
class ProductCodeClaim
{
    #[ORM\Id]
    #[ORM\Column(length: 36, options: ['fixed' => true])]
    private string $companyId;

    #[ORM\Id]
    #[ORM\Column(length: 50)]
    private string $code;

    #[ORM\Column]
    private \DateTimeImmutable $claimedAt;
}
