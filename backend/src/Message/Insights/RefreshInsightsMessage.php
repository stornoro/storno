<?php

declare(strict_types=1);

namespace App\Message\Insights;

/**
 * Asks for the summary rows of some partner-months of a company to be rewritten, after invoices
 * in them changed.
 */
final readonly class RefreshInsightsMessage
{
    /**
     * @param list<array{type: string, partyId: ?string, month: string}> $buckets
     */
    public function __construct(
        public string $companyId,
        public array $buckets,
    ) {
    }
}
