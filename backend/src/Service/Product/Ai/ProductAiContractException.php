<?php

declare(strict_types=1);

namespace App\Service\Product\Ai;

/** An answer that breaks the contract. Nothing of it is applied. */
final class ProductAiContractException extends \RuntimeException
{
    /** @param list<string> $errors */
    public function __construct(private readonly array $errors)
    {
        $shown = array_slice($errors, 0, 10);
        parent::__construct('The answer does not follow the contract, nothing was applied: ' . implode('; ', $shown)
            . (count($errors) > count($shown) ? sprintf(' (and %d more)', count($errors) - count($shown)) : ''));
    }

    /** @return list<string> */
    public function errors(): array
    {
        return $this->errors;
    }
}
