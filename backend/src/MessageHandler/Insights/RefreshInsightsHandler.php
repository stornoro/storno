<?php

declare(strict_types=1);

namespace App\MessageHandler\Insights;

use App\Message\Insights\RefreshInsightsMessage;
use App\Service\Insights\InsightsAggregator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class RefreshInsightsHandler
{
    public function __construct(private readonly InsightsAggregator $aggregator)
    {
    }

    public function __invoke(RefreshInsightsMessage $message): void
    {
        $this->aggregator->refresh($message->companyId, $message->buckets);
    }
}
