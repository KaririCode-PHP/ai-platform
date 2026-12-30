<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Integration\ServiceClient;

use KaririCode\AI\Platform\Enum\ProviderOutcome;
use KaririCode\AI\Platform\Exception\UnusableCompletionException;
use KaririCode\AI\Platform\ValueObject\ProviderResponse;
use KaririCode\Serializer\Core\StrictJsonReader;
use KaririCode\Serializer\Exception\MalformedPayloadException;
use KaririCode\Serializer\ValueObject\JsonObject;

/**
 * Reads the body of a response in the Chat Completions format: who answered,
 * how the answer ended, its text and its token counts. The text stays a text
 * here. The gates of BoundedChatModel read it.
 *
 * @internal
 */
final readonly class ChatCompletionsResponse
{
    /** The format needs about five levels, and a server may add something of its own. */
    private const int DEPTH = 64;

    /**
     * The most lists, objects and members of a response. The format needs fewer than a hundred. PHP takes up to 220 bytes
     * for each of them, so without this limit a body of 2 MiB can need more memory than a process has.
     */
    private const int MAX_PARTS = 10_000;

    private function __construct() {}

    /** @throws UnusableCompletionException when the body is not one whole answer in this format */
    public static function read(#[\SensitiveParameter] string $json): ProviderResponse
    {
        $response = self::decoded($json);
        $choice = self::onlyChoice(self::member($response, 'choices'));
        $message = self::object(self::member($choice, 'message'));
        $text = self::text($message, 'content');
        $outcome = self::outcome(self::member($choice, 'finish_reason'));
        $model = self::text($response, 'model');

        if ('' === $model) {
            throw UnusableCompletionException::notTheFormat();
        }
        if ('' !== self::text($message, 'refusal')) {
            $outcome = ProviderOutcome::Refused;
        }
        if ('' === $text && ProviderOutcome::Completed === $outcome) {
            throw UnusableCompletionException::withoutContent();
        }

        return new ProviderResponse(
            provider: ChatCompletionsProvider::NAME,
            revision: $model,
            outcome: $outcome,
            body: $text,
            inputTokens: self::tokens(self::member($response, 'usage'), 'prompt_tokens'),
            outputTokens: self::tokens(self::member($response, 'usage'), 'completion_tokens'),
        );
    }

    private static function decoded(#[\SensitiveParameter] string $json): JsonObject
    {
        if (self::hasTooManyParts($json)) {
            throw UnusableCompletionException::bodyTooLong();
        }

        try {
            return self::object(StrictJsonReader::read(json: $json, depth: self::DEPTH));
        } catch (MalformedPayloadException) {
            throw UnusableCompletionException::notTheFormat();
        }
    }

    /** Each part begins with a bracket or comes after a comma. The answer of the model is a text, so what is in it does not count. */
    private static function hasTooManyParts(#[\SensitiveParameter] string $json): bool
    {
        $parts = 0;
        $position = 0;
        while ($position < \strlen($json) && $parts <= self::MAX_PARTS) {
            $length = strcspn($json, '"', $position);
            foreach (['[', '{', ','] as $sign) {
                $parts += substr_count(haystack: $json, needle: $sign, offset: $position, length: $length);
            }
            $position = self::endOfText($json, $position + $length + 1);
        }

        return $parts > self::MAX_PARTS;
    }

    /** The position after the quotation mark that ends a text. A backslash takes the character after it along. */
    private static function endOfText(#[\SensitiveParameter] string $json, int $position): int
    {
        while ('\\' === ($json[$position += strcspn($json, '"\\', $position)] ?? '')) {
            $position += 2;
        }

        return $position + 1;
    }

    private static function onlyChoice(#[\SensitiveParameter] mixed $choices): JsonObject
    {
        if (\is_array($choices) && \count($choices) > 1) {
            throw UnusableCompletionException::severalAnswers();
        }

        return self::object(\is_array($choices) ? $choices[0] ?? null : null);
    }

    /** The request asks for no tool and no stream, so no other word of the format belongs here. */
    private static function outcome(mixed $reason): ProviderOutcome
    {
        return match ($reason) {
            'stop' => ProviderOutcome::Completed,
            'length' => ProviderOutcome::Incomplete,
            'content_filter' => ProviderOutcome::Refused,
            default => throw UnusableCompletionException::unknownFinishReason(),
        };
    }

    /** A member that is missing and one that is null say the same. */
    private static function member(#[\SensitiveParameter] JsonObject $object, string $name): mixed
    {
        return $object->members[$name] ?? null;
    }

    private static function object(#[\SensitiveParameter] mixed $value): JsonObject
    {
        return $value instanceof JsonObject ? $value : throw UnusableCompletionException::notTheFormat();
    }

    /** The text of a member, or an empty one when there is none. */
    private static function text(#[\SensitiveParameter] JsonObject $object, string $name): string
    {
        return self::string($object->members[$name] ?? '');
    }

    private static function string(#[\SensitiveParameter] mixed $value): string
    {
        return \is_string($value) ? $value : throw UnusableCompletionException::notTheFormat();
    }

    /** A count that is missing or impossible is unknown. It is information, so it does not spoil the answer. */
    private static function tokens(mixed $usage, string $name): ?int
    {
        return $usage instanceof JsonObject ? self::count(self::member($usage, $name)) : null;
    }

    private static function count(mixed $value): ?int
    {
        return \is_int($value) && $value >= 0 ? $value : null;
    }
}
