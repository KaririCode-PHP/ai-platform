<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\Serializer\Core\CanonicalJson;
use KaririCode\Serializer\ValueObject\JsonObject;

/**
 * The digest of everything that a request says: its prompt, its system text, its
 * capability and its schema. Two requests with the same digest ask the same
 * thing.
 *
 * A budget store keeps it with the reservation, so that one reservation cannot
 * serve two questions. ADR-005 says how another program computes it. The order
 * in which a schema names its fields does not count.
 *
 * It shows no part of the prompt. It does not keep a short prompt secret,
 * because whoever knows the schema can try the prompts that come to mind.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Enum\ChatCapability;
 * use KaririCode\AI\Platform\ValueObject\ChatRequest;
 * use KaririCode\AI\Platform\ValueObject\ObjectSchema;
 * use KaririCode\AI\Platform\ValueObject\RequestDigest;
 * use KaririCode\AI\Platform\ValueObject\StringSchema;
 *
 * $ask = static fn(string $prompt): ChatRequest => new ChatRequest($prompt,
 *     ChatCapability::StructuredResponse, new ObjectSchema(['status' => new StringSchema(1, 16)]));
 * $digest = RequestDigest::of($ask('Is invoice 42 paid?'));
 *
 * assert(strlen($digest->value) === 64);
 * assert($digest->value === RequestDigest::of($ask('Is invoice 42 paid?'))->value);
 * assert($digest->value !== RequestDigest::of($ask('Is invoice 43 paid?'))->value);
 * ```
 *
 * References: KC-AI-010-R10; ADR-005; RFC 8785.
 *
 * @experimental
 */
final readonly class RequestDigest
{
    private const string PURPOSE = 'kariricode.ai.request.v1';

    /** One level around the deepest schema, and one for the list that describes a field. */
    private const int DEPTH = ResponsePolicy::MAX_DEPTH + 2;

    /** @param string $value 64 lower-case hexadecimal digits */
    private function __construct(public string $value) {}

    public static function of(#[\SensitiveParameter] ChatRequest $request): self
    {
        $json = CanonicalJson::of(
            value: new JsonObject([
                'purpose' => self::PURPOSE,
                'capability' => $request->capability->value,
                'system' => $request->system,
                'prompt' => $request->prompt,
                'schema' => self::described($request->schema),
            ]),
            depth: self::DEPTH,
        );

        return new self(hash('sha256', $json));
    }

    private static function described(ObjectSchema $schema): JsonObject
    {
        $fields = [];
        foreach ($schema->fields as $name => $field) {
            $fields[$name] = match (true) {
                $field instanceof ObjectSchema => self::described($field),
                // Canonical JSON refuses large integers, so the limits are text.
                $field instanceof StringSchema => ['string', (string) $field->minLength, (string) $field->maxLength],
                $field instanceof IntegerSchema => ['integer', (string) $field->minimum, (string) $field->maximum],
            };
        }

        return new JsonObject($fields);
    }
}
