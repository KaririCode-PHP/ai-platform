<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Exception\InvalidProviderSetupException;

/**
 * The most tokens that a model may write for one answer. It limits what the
 * output of a call can cost, so the ceiling of a reservation is computed from
 * it.
 *
 * The Chat Completions format has two names for it:
 *
 * - maxTokens() sends "max_tokens". Most servers know this name.
 * - maxCompletionTokens() sends "max_completion_tokens". Take it for a model
 *   that refuses the older name, and for no other: a server that does not know
 *   it may ignore it, and then nothing limits the answer.
 *
 * Preconditions: at least one token.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\ValueObject\OutputLimit;
 *
 * $limit = OutputLimit::maxTokens(512);
 *
 * assert($limit->field === 'max_tokens' && $limit->tokens === 512);
 * // 512 tokens at 0.60 dollars for a million of them, in millionths of a dollar
 * assert((int) ceil($limit->tokens * 0.60) === 308);
 * ```
 *
 * References: KC-AI-010-R07; ADR-008.
 *
 * @experimental
 */
final readonly class OutputLimit
{
    private function __construct(public string $field, public int $tokens)
    {
        if ($tokens < 1) {
            throw InvalidProviderSetupException::outputLimitBelowOne();
        }
    }

    /** @throws InvalidProviderSetupException when the limit is below one token */
    public static function maxTokens(int $tokens): self
    {
        return new self('max_tokens', $tokens);
    }

    /** @throws InvalidProviderSetupException when the limit is below one token */
    public static function maxCompletionTokens(int $tokens): self
    {
        return new self('max_completion_tokens', $tokens);
    }
}
