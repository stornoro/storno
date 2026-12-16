<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Product\Ai\ProductAiContract;
use App\Service\Product\Ai\Provider\AnthropicProvider;
use App\Service\Product\Ai\Provider\OllamaProvider;
use App\Service\Product\Ai\Provider\OpenAiCompatibleProvider;
use App\Service\Product\Ai\Provider\ProductAiProviderException;
use App\Service\Product\Ai\Provider\ProductAiProviderFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Which provider the environment picks, and the request each one sends, against canned HTTP
 * answers. Nothing leaves the machine.
 */
class ProductAiProviderTest extends TestCase
{
    /** @var list<array{method: string, url: string, headers: list<string>, body: array}> */
    private array $requests = [];

    /** @param list<MockResponse> $responses */
    private function factory(array $env, array $responses = []): ProductAiProviderFactory
    {
        $this->requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $options['headers'] ?? [], 'body' => json_decode($options['body'] ?? 'null', true)];

            return array_shift($responses) ?? new MockResponse('{}', ['http_code' => 500]);
        });

        return new ProductAiProviderFactory(
            $http,
            new NullLogger(),
            new ProductAiContract(\dirname(__DIR__, 2)),
            $env['AI_PROVIDER'] ?? '',
            $env['ANTHROPIC_API_KEY'] ?? '',
            $env['ANTHROPIC_MODEL'] ?? '',
            $env['OPENAI_API_KEY'] ?? '',
            $env['OPENAI_BASE_URL'] ?? '',
            $env['OPENAI_MODEL'] ?? '',
            $env['OLLAMA_BASE_URL'] ?? '',
            $env['OLLAMA_MODEL'] ?? '',
            0.0,
        );
    }

    private function header(string $name): ?string
    {
        foreach ($this->requests[0]['headers'] as $line) {
            [$key, $value] = array_map('trim', explode(':', $line, 2));
            if (strtolower($key) === strtolower($name)) {
                return $value;
            }
        }

        return null;
    }

    public function testNothingSetMeansNoProvider(): void
    {
        self::assertNull($this->factory([])->create());
        self::assertSame([], $this->factory([])->enabled());
    }

    public function testAnthropicRequestAndAnswer(): void
    {
        $provider = $this->factory(['ANTHROPIC_API_KEY' => 'sk-test'], [
            new MockResponse(json_encode(['type' => 'message', 'stop_reason' => 'end_turn', 'content' => [['type' => 'thinking', 'thinking' => '...'], ['type' => 'text', 'text' => '{"groups":[],"categories":[]}']]])),
        ])->create();

        self::assertInstanceOf(AnthropicProvider::class, $provider);
        self::assertSame('{"groups":[],"categories":[]}', $provider->complete('the system prompt', '{"products":[]}'));
        self::assertSame('POST', $this->requests[0]['method']);
        self::assertSame('https://api.anthropic.com/v1/messages', $this->requests[0]['url']);
        self::assertSame('sk-test', $this->header('x-api-key'));
        self::assertSame('2023-06-01', $this->header('anthropic-version'));
        $body = $this->requests[0]['body'];
        self::assertSame('claude-haiku-5-5', $body['model']);
        self::assertSame('the system prompt', $body['system']);
        self::assertSame([['role' => 'user', 'content' => '{"products":[]}']], $body['messages']);
        self::assertSame('json_schema', $body['output_config']['format']['type']);
        self::assertSame(['groups', 'categories'], $body['output_config']['format']['schema']['required']);
        self::assertGreaterThan(0, $body['max_tokens']);
    }

    public function testAnthropicModelOverrideAndStructuredOutputFallback(): void
    {
        $provider = $this->factory(['ANTHROPIC_API_KEY' => 'sk-test', 'ANTHROPIC_MODEL' => 'claude-sonnet-5-5'], [
            new MockResponse(json_encode(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'output_config: not supported by this model']]), ['http_code' => 400]),
            new MockResponse(json_encode(['content' => [['type' => 'text', 'text' => '{}']]])),
        ])->create();

        self::assertSame('{}', $provider->complete('s', 'u'));
        self::assertCount(2, $this->requests);
        self::assertSame('claude-sonnet-5-5', $this->requests[0]['body']['model']);
        self::assertArrayNotHasKey('output_config', $this->requests[1]['body']);
    }

    public function testOneRetryOn429Then5xxFails(): void
    {
        $provider = $this->factory(['ANTHROPIC_API_KEY' => 'k'], [
            new MockResponse('{"error":{"message":"rate limited"}}', ['http_code' => 429]),
            new MockResponse(json_encode(['content' => [['type' => 'text', 'text' => 'ok']]])),
        ])->create();
        self::assertSame('ok', $provider->complete('s', 'u'));
        self::assertCount(2, $this->requests);

        $provider = $this->factory(['ANTHROPIC_API_KEY' => 'sk-secret-key'], [
            new MockResponse('{"error":{"message":"overloaded"}}', ['http_code' => 529]),
            new MockResponse('{"error":{"message":"overloaded"}}', ['http_code' => 529]),
            new MockResponse(json_encode(['content' => [['type' => 'text', 'text' => 'never']]])),
        ])->create();
        try {
            $provider->complete('s', 'u');
            self::fail('a second 5xx is an error');
        } catch (ProductAiProviderException $e) {
            self::assertStringContainsString('HTTP 529 overloaded', $e->getMessage());
            self::assertStringNotContainsString('sk-secret-key', $e->getMessage());
        }
        self::assertCount(2, $this->requests);
    }

    public function testAnswerCutAtMaxTokensIsAnError(): void
    {
        $provider = $this->factory(['ANTHROPIC_API_KEY' => 'k'], [
            new MockResponse(json_encode(['stop_reason' => 'max_tokens', 'content' => [['type' => 'text', 'text' => '{"groups": [']]])),
        ])->create();
        $this->expectException(ProductAiProviderException::class);
        $this->expectExceptionMessage('cut');
        $provider->complete('s', 'u');
    }

    public function testDefaultOrderAndAiProvider(): void
    {
        $all = ['ANTHROPIC_API_KEY' => 'a', 'OPENAI_API_KEY' => 'o', 'OPENAI_MODEL' => 'gpt-test', 'OLLAMA_BASE_URL' => 'http://ollama:11434', 'OLLAMA_MODEL' => 'llama-test'];
        self::assertSame(['anthropic', 'openai', 'ollama'], $this->factory($all)->enabled());
        self::assertInstanceOf(AnthropicProvider::class, $this->factory($all)->create());
        self::assertInstanceOf(OpenAiCompatibleProvider::class, $this->factory(['AI_PROVIDER' => 'openai'] + $all)->create());
        self::assertInstanceOf(OllamaProvider::class, $this->factory(['AI_PROVIDER' => 'OLLAMA'] + $all)->create());
        unset($all['ANTHROPIC_API_KEY']);
        self::assertInstanceOf(OpenAiCompatibleProvider::class, $this->factory($all)->create());
    }

    public function testOpenAiCompatibleRequest(): void
    {
        $provider = $this->factory(['OPENAI_API_KEY' => 'sk-o', 'OPENAI_BASE_URL' => 'https://llm.example.test/v1/', 'OPENAI_MODEL' => 'gpt-test'], [
            new MockResponse(json_encode(['choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => '{"groups":[],"categories":[]}']]]])),
        ])->create();

        self::assertSame('{"groups":[],"categories":[]}', $provider->complete('sys', 'usr'));
        self::assertSame('https://llm.example.test/v1/chat/completions', $this->requests[0]['url']);
        self::assertSame('Bearer sk-o', $this->header('authorization'));
        self::assertSame('gpt-test', $this->requests[0]['body']['model']);
        self::assertSame([['role' => 'system', 'content' => 'sys'], ['role' => 'user', 'content' => 'usr']], $this->requests[0]['body']['messages']);
        self::assertSame(['type' => 'json_object'], $this->requests[0]['body']['response_format']);

        $provider = $this->factory(['OPENAI_API_KEY' => 'sk-o', 'OPENAI_MODEL' => 'm'], [new MockResponse('{"choices":[{"message":{"content":"x"}}]}')])->create();
        $provider->complete('s', 'u');
        self::assertSame('https://api.openai.com/v1/chat/completions', $this->requests[0]['url']);
    }

    public function testOllamaRequest(): void
    {
        $provider = $this->factory(['OLLAMA_BASE_URL' => 'http://ollama:11434', 'OLLAMA_MODEL' => 'llama-test'], [
            new MockResponse(json_encode(['message' => ['role' => 'assistant', 'content' => '{"groups":[],"categories":[]}'], 'done' => true])),
        ])->create();

        self::assertSame('{"groups":[],"categories":[]}', $provider->complete('sys', 'usr'));
        self::assertSame('http://ollama:11434/api/chat', $this->requests[0]['url']);
        self::assertFalse($this->requests[0]['body']['stream']);
        self::assertSame('json', $this->requests[0]['body']['format']);
        self::assertSame('llama-test', $this->requests[0]['body']['model']);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function badSetups(): iterable
    {
        yield 'openai without a model' => [['OPENAI_API_KEY' => 'o'], 'OPENAI_API_KEY is set, so OPENAI_MODEL is required.'];
        yield 'ollama without a model' => [['OLLAMA_BASE_URL' => 'http://x'], 'OLLAMA_BASE_URL is set, so OLLAMA_MODEL is required.'];
        yield 'picked but not set' => [['AI_PROVIDER' => 'ollama', 'ANTHROPIC_API_KEY' => 'a'], 'AI_PROVIDER is ollama, but OLLAMA_BASE_URL is empty.'];
        yield 'unknown name' => [['AI_PROVIDER' => 'gemini', 'ANTHROPIC_API_KEY' => 'a'], 'AI_PROVIDER is "gemini"; use anthropic, openai or ollama.'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badSetups')]
    public function testBadSetupsAreClearErrors(array $env, string $message): void
    {
        $this->expectException(ProductAiProviderException::class);
        $this->expectExceptionMessage($message);
        $this->factory($env)->create();
    }
}
