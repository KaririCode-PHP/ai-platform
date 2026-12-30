<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Provider;

use KaririCode\AI\Platform\Exception\InvalidResponsePolicyException;

/**
 * Host-owned local transport identity and finite response limits. P1 bounds
 * a buffered response to one MiB and the Serializer's default depth or less.
 * This is not a streaming allocation or network deadline guarantee (P3/P4).
 * @api
 */
final readonly class ResponsePolicy
{
    public const int MAX_BYTES = 1_048_576;
    public const int MAX_DEPTH = 512;

    /** @var int<1, 1048576> */
    public int $maxBytes;

    /** @var int<1, 512> */
    public int $maxDepth;

    public function __construct(
        public string $provider,
        public string $revision,
        int $maxBytes,
        int $maxDepth,
    ) {
        if ('' === $provider || '' === $revision || $maxBytes < 1 || $maxBytes > self::MAX_BYTES
            || $maxDepth < 1 || $maxDepth > self::MAX_DEPTH) {
            throw InvalidResponsePolicyException::invalid();
        }

        $this->maxBytes = $maxBytes;
        $this->maxDepth = $maxDepth;
    }

    public function admits(#[\SensitiveParameter] ProviderResponse $response): bool
    {
        if ($response->provider !== $this->provider || $response->revision !== $this->revision
            || \strlen($response->body) > $this->maxBytes) {
            return false;
        }

        // Every open container needs one literal opening delimiter. Counting
        // quoted delimiters can only overestimate nesting. Fall back to the
        // grammar-aware check whenever the upper bound is inconclusive.
        if (substr_count($response->body, '{') + substr_count($response->body, '[') <= $this->maxDepth) {
            return true;
        }

        // Only classify depth exhaustion here. Grammar and duplicate names
        // belong to gate three; a refusal need not carry parseable JSON.
        return json_validate(json: $response->body, depth: $this->maxDepth + 1) || JSON_ERROR_DEPTH !== json_last_error();
    }
}
