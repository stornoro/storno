<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * When the AI product pass last finished for a company. `app:products:ai-group --all` and
 * `app:products:ai-companies` take the companies with products changed after it. Written with
 * plain SQL by ProductAiRunStore.
 */
#[ORM\Entity]
#[ORM\Table(name: 'product_ai_run')]
class ProductAiRun
{
    #[ORM\Id]
    #[ORM\Column(length: 36, options: ['fixed' => true])]
    private string $companyId;

    /** The time the export of the last finished run started. */
    #[ORM\Column]
    private \DateTimeImmutable $lastRunAt;
}
