<?php

declare(strict_types=1);

namespace App\Service\Product\Ai\Provider;

/**
 * Claude through the Messages API (POST https://api.anthropic.com/v1/messages). Asks for the
 * answer schema with output_config.format (structured outputs); when the API refuses that field
 * with a 400, sends the request once more without it and relies on the prompt. The answer is the
 * text of the first text block.
 */
final class AnthropicProvider implements ProductAiProviderInterface
{
    public const URL = 'https://api.anthropic.com/v1/messages';
    public const VERSION = '2023-06-01';
    public const DEFAULT_MODEL = 'claude-haiku-5-5';
    public const MAX_TOKENS = 16000;

    /** @param array<string, mixed>|null $schema answer schema for output_config, null to send none */
    public function __construct(
        private readonly ProviderHttp $http,
        private readonly string $apiKey,
        private readonly string $model,
        private readonly ?array $schema,
    ) {
    }

    public function name(): string
    {
        return 'anthropic (' . $this->model . ')';
    }

    public function complete(string $system, string $user): string
    {
        $body = [
            'model' => $this->model,
            'max_tokens' => self::MAX_TOKENS,
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $user]],
        ];
        if ($this->schema !== null) {
            $body['output_config'] = ['format' => ['type' => 'json_schema', 'schema' => $this->schema]];
        }
        $headers = ['x-api-key' => $this->apiKey, 'anthropic-version' => self::VERSION, 'content-type' => 'application/json'];

        [$status, $data] = $this->http->postJson('anthropic', self::URL, $headers, $body);
        if ($status === 400 && isset($body['output_config']) && str_contains(strtolower(ProviderHttp::errorText($data)), 'output_config')) {
            unset($body['output_config']);
            [$status, $data] = $this->http->postJson('anthropic', self::URL, $headers, $body);
        }
        if ($status !== 200) {
            throw new ProductAiProviderException(sprintf('anthropic: HTTP %d %s', $status, ProviderHttp::errorText($data)));
        }
        if (($data['stop_reason'] ?? null) === 'max_tokens') {
            throw new ProductAiProviderException(sprintf('anthropic: the answer was cut at %d tokens; send fewer products per batch', self::MAX_TOKENS));
        }
        foreach ($data['content'] ?? [] as $block) {
            if (($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                return $block['text'];
            }
        }

        throw new ProductAiProviderException('anthropic: the answer has no text block');
    }
}
