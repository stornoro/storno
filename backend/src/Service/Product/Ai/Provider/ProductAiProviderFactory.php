<?php

declare(strict_types=1);

namespace App\Service\Product\Ai\Provider;

use App\Service\Product\Ai\ProductAiContract;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Picks the model API from the environment. Each provider is enabled by its own variables:
 *
 * - anthropic: ANTHROPIC_API_KEY (model ANTHROPIC_MODEL, default claude-haiku-5-5);
 * - openai: OPENAI_API_KEY and OPENAI_MODEL, base URL OPENAI_BASE_URL (default https://api.openai.com/v1);
 * - ollama: OLLAMA_BASE_URL and OLLAMA_MODEL.
 *
 * AI_PROVIDER (anthropic, openai, ollama) picks one when several are enabled; without it the
 * first enabled in that order wins. With none enabled create() returns null.
 */
class ProductAiProviderFactory
{
    public const PROVIDERS = ['anthropic', 'openai', 'ollama'];
    public const NONE_SET = 'No AI provider is set: set ANTHROPIC_API_KEY, or OPENAI_API_KEY with OPENAI_MODEL, or OLLAMA_BASE_URL with OLLAMA_MODEL to enable one.';

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly LoggerInterface $logger,
        private readonly ProductAiContract $contract,
        private readonly string $aiProvider = '',
        private readonly string $anthropicApiKey = '',
        private readonly string $anthropicModel = '',
        private readonly string $openaiApiKey = '',
        private readonly string $openaiBaseUrl = '',
        private readonly string $openaiModel = '',
        private readonly string $ollamaBaseUrl = '',
        private readonly string $ollamaModel = '',
        private readonly float $retryWait = 2.0,
    ) {
    }

    /** @return list<string> the providers whose enabling variable is set, in the default order */
    public function enabled(): array
    {
        return array_values(array_filter([
            trim($this->anthropicApiKey) !== '' ? 'anthropic' : null,
            trim($this->openaiApiKey) !== '' ? 'openai' : null,
            trim($this->ollamaBaseUrl) !== '' ? 'ollama' : null,
        ]));
    }

    /**
     * The provider to use, or null when none is enabled.
     *
     * @throws ProductAiProviderException when AI_PROVIDER names an unknown or disabled provider, or a required model is missing
     */
    public function create(): ?ProductAiProviderInterface
    {
        $enabled = $this->enabled();
        $choice = strtolower(trim($this->aiProvider));
        if ($choice !== '') {
            if (!in_array($choice, self::PROVIDERS, true)) {
                throw new ProductAiProviderException(sprintf('AI_PROVIDER is "%s"; use anthropic, openai or ollama.', $this->aiProvider));
            }
            if (!in_array($choice, $enabled, true)) {
                throw new ProductAiProviderException(sprintf('AI_PROVIDER is %s, but %s is empty.', $choice, match ($choice) {
                    'anthropic' => 'ANTHROPIC_API_KEY',
                    'openai' => 'OPENAI_API_KEY',
                    'ollama' => 'OLLAMA_BASE_URL',
                }));
            }
        } elseif ($enabled === []) {
            return null;
        } else {
            $choice = $enabled[0];
        }

        $http = new ProviderHttp($this->http, $this->logger, $this->retryWait);

        return match ($choice) {
            'anthropic' => new AnthropicProvider($http, trim($this->anthropicApiKey), trim($this->anthropicModel) ?: AnthropicProvider::DEFAULT_MODEL, $this->contract->schema()),
            'openai' => new OpenAiCompatibleProvider($http, trim($this->openaiApiKey), trim($this->openaiBaseUrl) ?: OpenAiCompatibleProvider::DEFAULT_BASE_URL, $this->required($this->openaiModel, 'OPENAI_MODEL', 'OPENAI_API_KEY')),
            'ollama' => new OllamaProvider($http, trim($this->ollamaBaseUrl), $this->required($this->ollamaModel, 'OLLAMA_MODEL', 'OLLAMA_BASE_URL')),
        };
    }

    private function required(string $value, string $name, string $enabledBy): string
    {
        if (trim($value) === '') {
            throw new ProductAiProviderException(sprintf('%s is set, so %s is required.', $enabledBy, $name));
        }

        return trim($value);
    }
}
