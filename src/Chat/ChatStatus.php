<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Chat;

/**
 * Expected outcomes, distinct from dependency faults.
 * @api
 */
enum ChatStatus: string
{
    case Succeeded = 'succeeded';
    case UnsupportedCapability = 'unsupported_capability';
    case Refused = 'refused';
    case Incomplete = 'incomplete';
}
