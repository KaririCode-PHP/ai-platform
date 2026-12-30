<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\DeadlineExceededException;

/**
 * No answer came within the timeout of the provider. The model may have worked
 * all the same, so the call can cost something, and a governed call keeps its
 * ceiling until that is known.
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
 * use KaririCode\AI\Platform\Exception\ProviderTimeoutException;
 *
 * try {
 *     throw ProviderTimeoutException::noAnswer();   // a provider does this
 * } catch (ProviderTimeoutException $failure) {
 *     assert($failure->errorCode === PlatformCode::ProviderTimeout);
 * }
 * assert(isset($failure));
 * ```
 *
 * References: KC-AI-010-R07, R09; ADR-008.
 *
 * @experimental
 */
final class ProviderTimeoutException extends DeadlineExceededException
{
    private function __construct()
    {
        parent::__construct(errorCode: PlatformCode::ProviderTimeout, message: 'The provider did not answer within the timeout. The call can cost something all the same.');
    }

    public static function noAnswer(): self
    {
        return new self();
    }
}
