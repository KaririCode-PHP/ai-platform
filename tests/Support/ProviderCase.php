<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Support;

use KaririCode\Serializer\Core\StrictJsonReader;
use KaririCode\Serializer\ValueObject\JsonObject;

/**
 * One case of tests/fixtures/chat-completions.cases.json: what a server sends back, and what the application gets.
 *
 * - status, headers: of the response; 200 and none when they are missing
 * - answer or text: its body, as a JSON value or as it is
 * - padding: so many spaces after the body, which JSON allows
 * - announced: the length that the response states, when it is not the true one
 * - delayMs, timeoutSeconds: how long the server waits, and how long the provider does
 */
final readonly class ProviderCase
{
    public string $response;
    public int $delayMs;
    public float $timeoutSeconds;
    /** @var array<array-key, mixed> */
    public array $expected;

    private function __construct(JsonObject $case)
    {
        $text = \is_string($case->members['text'] ?? null) ? $case->members['text'] : json_encode(self::plain($case->members['answer'] ?? null), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $body = $text . str_repeat(' ', self::whole($case->members['padding'] ?? 0));
        $this->response = LoopbackProvider::response(
            status: self::whole($case->members['status'] ?? 200),
            body: $body,
            headers: self::texts($case->members['headers'] ?? null),
            announced: self::whole($case->members['announced'] ?? \strlen($body)),
        );
        $this->delayMs = self::whole($case->members['delayMs'] ?? 0);
        $timeout = $case->members['timeoutSeconds'] ?? 5.0;
        $this->timeoutSeconds = \is_float($timeout) ? $timeout : 5.0;
        \assert($case->members['expected'] instanceof JsonObject);
        $this->expected = $case->members['expected']->members;
    }

    /** @return iterable<string, array{self}> */
    public static function all(): iterable
    {
        $cases = StrictJsonReader::read(SourceTree::read('tests/fixtures/chat-completions.cases.json'));
        \assert(\is_array($cases));

        foreach ($cases as $case) {
            \assert($case instanceof JsonObject && \is_string($case->members['id']));
            yield $case->members['id'] => [new self($case)];
        }
    }

    private static function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof JsonObject => (object) array_map(self::plain(...), $value->members),
            \is_array($value) => array_map(self::plain(...), $value),
            default => $value,
        };
    }

    private static function whole(mixed $value): int
    {
        \assert(\is_int($value));

        return $value;
    }

    /** @return array<string, string> */
    private static function texts(mixed $headers): array
    {
        $texts = [];
        foreach ($headers instanceof JsonObject ? $headers->members : [] as $name => $value) {
            \assert(\is_string($value));
            $texts[(string) $name] = $value;
        }

        return $texts;
    }
}
