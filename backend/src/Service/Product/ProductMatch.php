<?php

declare(strict_types=1);

namespace App\Service\Product;

use App\Entity\Product;

/** The product a line resolved to, and whether the lookup created it. */
final class ProductMatch
{
    public function __construct(
        public readonly Product $product,
        public readonly bool $created,
    ) {
    }
}
