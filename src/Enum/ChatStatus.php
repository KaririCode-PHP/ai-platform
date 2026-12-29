<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Enum;

/**
 * How a question to a model ended. All four are expected, so they are results and
 * no exceptions. Only a success has a value.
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
 * use KaririCode\AI\Platform\Enum\ChatStatus;
 * use KaririCode\AI\Platform\ValueObject\ChatResult;
 *
 * $status = ChatResult::unsupported()->status;
 *
 * assert($status === ChatStatus::UnsupportedCapability);
 * assert($status->value === 'unsupported_capability');
 * ```
 *
 * References: KC-AI-010-R08; ADR-004.
 *
 * @experimental
 */
enum ChatStatus: string
{
    /** There is a value, and it passed every check. */
    case Succeeded = 'succeeded';

    /** The provider cannot do what the request needs. Nothing was sent. */
    case UnsupportedCapability = 'unsupported_capability';

    /** The model or a filter of its provider refused to answer. */
    case Refused = 'refused';

    /** The answer reached the limit of the output before it was complete. */
    case Incomplete = 'incomplete';
}
