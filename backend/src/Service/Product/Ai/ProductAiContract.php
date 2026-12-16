<?php

declare(strict_types=1);

namespace App\Service\Product\Ai;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * What a model is asked and what it must answer, for the AI product pass.
 *
 * The prompt is backend/resources/ai/product-grouping-prompt.md and the answer schema is
 * backend/resources/ai/product-grouping-answer.schema.json. Both files are the one source: the
 * built-in providers, the host script (deploy/product-ai-group.sh, which reads them out of the
 * container) and the validation here read them.
 *
 * The answer:
 *
 *     {"groups": [{"productIds": ["<id>", "<id>", ...], "name": "...", "confidence": 0.0-1.0, "reason": "..."}],
 *      "categories": [{"productId": "<id>", "category": "...", "confidence": 0.0-1.0}]}
 *
 * parse() checks the answer against the schema file (types, required keys, no other keys) and
 * then what the schema leaves out: two or more distinct uuids per group, an id in one group at
 * most, confidence from 0 to 1, a name of 1 to 255 characters, a category of 1 to 100
 * characters, a reason of at most 500 characters. One error rejects the whole answer.
 */
class ProductAiContract
{
    public const PROMPT_FILE = 'resources/ai/product-grouping-prompt.md';
    public const SCHEMA_FILE = 'resources/ai/product-grouping-answer.schema.json';

    /** A group at or above this confidence is merged when every check passes. */
    public const GROUP_CONFIDENCE = 0.9;
    /** A category at or above this confidence is applied. */
    public const CATEGORY_CONFIDENCE = 0.8;
    /** At most this many categories are created in one run. */
    public const NEW_CATEGORY_CAP = 12;
    /** Products per request in app:products:ai-group. */
    public const BATCH_SIZE = 150;

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    private ?array $schema = null;

    public function __construct(#[Autowire('%kernel.project_dir%')] private readonly string $projectDir)
    {
    }

    public function prompt(): string
    {
        return $this->read(self::PROMPT_FILE);
    }

    /** @return array<string, mixed> */
    public function schema(): array
    {
        return $this->schema ??= json_decode($this->read(self::SCHEMA_FILE), true, 64, JSON_THROW_ON_ERROR);
    }

    /**
     * Decodes and validates an answer. Accepts the JSON object alone or wrapped in a ``` fence.
     *
     * @return array{groups: list<array{productIds: list<string>, name: string, confidence: float, reason: string}>,
     *               categories: list<array{productId: string, category: string, confidence: float}>}
     *
     * @throws ProductAiContractException
     */
    public function parse(string $raw): array
    {
        $text = trim($raw);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/si', $text, $m) === 1) {
            $text = $m[1];
        }
        if ($text === '') {
            throw new ProductAiContractException(['the answer is empty']);
        }
        try {
            $data = json_decode($text, false, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ProductAiContractException(['the answer is not valid JSON: ' . $e->getMessage()]);
        }

        $errors = [];
        $this->check($data, $this->schema(), '$', $errors);
        if ($errors === []) {
            $this->checkMeaning($data, $errors);
        }
        if ($errors !== []) {
            throw new ProductAiContractException($errors);
        }

        $answer = json_decode($text, true, 64, JSON_THROW_ON_ERROR);
        foreach ($answer['groups'] as &$group) {
            $group['productIds'] = array_values(array_map(static fn (string $id): string => strtolower(trim($id)), $group['productIds']));
            $group['name'] = trim($group['name']);
            $group['reason'] = trim($group['reason']);
            $group['confidence'] = (float) $group['confidence'];
        }
        unset($group);
        foreach ($answer['categories'] as &$category) {
            $category['productId'] = strtolower(trim($category['productId']));
            $category['category'] = trim($category['category']);
            $category['confidence'] = (float) $category['confidence'];
        }
        unset($category);

        return ['groups' => $answer['groups'], 'categories' => $answer['categories']];
    }

    /**
     * The keywords of the schema file: type, properties, required, additionalProperties, items.
     *
     * @param list<string> $errors
     */
    private function check(mixed $value, array $schema, string $path, array &$errors): void
    {
        $type = $schema['type'] ?? null;
        $ok = match ($type) {
            'object' => $value instanceof \stdClass,
            'array' => is_array($value) && array_is_list($value),
            'string' => is_string($value),
            'number' => is_int($value) || is_float($value),
            'integer' => is_int($value),
            'boolean' => is_bool($value),
            null => true,
            default => false,
        };
        if (!$ok) {
            $errors[] = sprintf('%s: must be %s %s', $path, $type === 'array' || $type === 'object' || $type === 'integer' ? 'an' : 'a', $type);

            return;
        }
        if ($type === 'object') {
            $properties = $schema['properties'] ?? [];
            foreach ($schema['required'] ?? [] as $key) {
                if (!property_exists($value, $key)) {
                    $errors[] = sprintf('%s: missing "%s"', $path, $key);
                }
            }
            foreach (get_object_vars($value) as $key => $item) {
                if (isset($properties[$key])) {
                    $this->check($item, $properties[$key], $path . '.' . $key, $errors);
                } elseif (($schema['additionalProperties'] ?? true) === false) {
                    $errors[] = sprintf('%s: unknown key "%s"', $path, $key);
                }
            }
        }
        if ($type === 'array' && isset($schema['items'])) {
            foreach ($value as $i => $item) {
                $this->check($item, $schema['items'], sprintf('%s[%d]', $path, $i), $errors);
            }
        }
    }

    /** @param list<string> $errors */
    private function checkMeaning(\stdClass $data, array &$errors): void
    {
        $seen = [];
        foreach ($data->groups as $i => $group) {
            $path = sprintf('$.groups[%d]', $i);
            $ids = array_map(static fn (string $id): string => strtolower(trim($id)), $group->productIds);
            foreach ($ids as $id) {
                if (preg_match(self::UUID, $id) !== 1) {
                    $errors[] = sprintf('%s.productIds: "%s" is not a product id', $path, mb_substr($id, 0, 60));
                }
            }
            if (count(array_unique($ids)) < 2) {
                $errors[] = sprintf('%s.productIds: needs 2 or more different ids', $path);
            }
            if (count(array_unique($ids)) !== count($ids)) {
                $errors[] = sprintf('%s.productIds: an id appears twice', $path);
            }
            foreach (array_unique($ids) as $id) {
                if (isset($seen[$id])) {
                    $errors[] = sprintf('%s.productIds: %s is also in groups[%d]', $path, $id, $seen[$id]);
                }
                $seen[$id] ??= $i;
            }
            $this->checkText($group->name, 255, $path . '.name', $errors, true);
            $this->checkText($group->reason, 500, $path . '.reason', $errors, false);
            $this->checkConfidence($group->confidence, $path, $errors);
        }

        $categorised = [];
        foreach ($data->categories as $i => $category) {
            $path = sprintf('$.categories[%d]', $i);
            $id = strtolower(trim($category->productId));
            if (preg_match(self::UUID, $id) !== 1) {
                $errors[] = sprintf('%s.productId: "%s" is not a product id', $path, mb_substr($id, 0, 60));
            }
            if (isset($categorised[$id])) {
                $errors[] = sprintf('%s.productId: %s already has a category in categories[%d]', $path, $id, $categorised[$id]);
            }
            $categorised[$id] ??= $i;
            $this->checkText($category->category, 100, $path . '.category', $errors, true);
            $this->checkConfidence($category->confidence, $path, $errors);
        }
    }

    /** @param list<string> $errors */
    private function checkText(string $text, int $max, string $path, array &$errors, bool $required): void
    {
        $length = mb_strlen(trim($text));
        if ($required && $length === 0) {
            $errors[] = $path . ': must not be empty';
        }
        if ($length > $max) {
            $errors[] = sprintf('%s: longer than %d characters', $path, $max);
        }
    }

    /** @param list<string> $errors */
    private function checkConfidence(int|float $confidence, string $path, array &$errors): void
    {
        if ($confidence < 0 || $confidence > 1) {
            $errors[] = $path . '.confidence: must be from 0 to 1';
        }
    }

    private function read(string $file): string
    {
        $content = @file_get_contents($this->projectDir . '/' . $file);
        if ($content === false) {
            throw new \RuntimeException(sprintf('Cannot read %s.', $file));
        }

        return $content;
    }
}
