<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\RuntimeException;

/**
 * The provider cannot answer now, and later it may: it has too much to do, it
 * has failed, or there is no connection to it.
 *
 * $status is the number of the HTTP status, or null when no response came. The
 * words of the provider are not repeated, because the prompt can be in them.
 *
 * Another request is a decision of the application: this one can have cost
 * something, and a governed call keeps its ceiling until that is known.
 *
 * Preconditions: none.
 *
 * Thread-safety: belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Exception\PlatformCode;
 * use KaririCode\AI\Platform\Exception\ProviderUnavailableException;
 *
 * try {
 *     throw ProviderUnavailableException::busy(429);   // a provider does this
 * } catch (ProviderUnavailableException $failure) {
 *     assert($failure->errorCode === PlatformCode::ProviderUnavailable);
 *     assert($failure->status === 429);
 * }
 * assert(isset($failure));
 * ```
 *
 * References: KC-AI-010-R07; ADR-008.
 *
 * @experimental
 */
final class ProviderUnavailableException extends RuntimeException
{
    private function __construct(string $message, public readonly ?int $status = null, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: PlatformCode::ProviderUnavailable, message: $message, previous: $previous);
    }

    public static function busy(int $status): self
    {
        return new self('The provider takes no more requests at the moment.', $status);
    }

    public static function failed(int $status): self
    {
        return new self('The provider has a failure of its own.', $status);
    }

    /** The previous exception has the words of the network and not the request. */
    public static function unreachable(\Throwable $previous): self
    {
        return new self(message: 'There is no connection to the provider. The previous exception says why.', previous: $previous);
    }
}
