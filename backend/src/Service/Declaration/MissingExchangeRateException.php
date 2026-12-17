<?php

declare(strict_types=1);

namespace App\Service\Declaration;

/**
 * A return cannot be generated because some foreign currency amounts have no rate in lei. Extends
 * InvalidArgumentException, which the API answers with 400 and the message.
 */
final class MissingExchangeRateException extends \InvalidArgumentException
{
    /** @param array<string, int> $documents documents without a rate, by currency */
    public function __construct(public readonly array $documents, ?string $example = null)
    {
        $parts = [];
        foreach ($documents as $currency => $count) {
            $parts[] = sprintf('%d %s in %s', $count, $count === 1 ? 'factura' : 'facturi', $currency);
        }
        parent::__construct(sprintf(
            'Nu exista curs de schimb pentru %s%s. Declaratia nu a fost generata, pentru ca sumele in valuta ar fi intrat ca lei. Completeaza cursul pe facturi sau incearca din nou mai tarziu.',
            implode(', ', $parts),
            $example !== null ? sprintf(' (de exemplu %s)', $example) : '',
        ));
    }
}
