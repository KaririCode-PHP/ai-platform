<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Enum;

/**
 * Expected outcomes, distinct from dependency faults.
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
 * @api
 */
enum ChatStatus: string
{
    case Succeeded = 'succeeded';
    case UnsupportedCapability = 'unsupported_capability';
    case Refused = 'refused';
    case Incomplete = 'incomplete';
}
