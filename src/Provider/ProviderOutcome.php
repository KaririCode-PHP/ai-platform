<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Provider;

/**
 * Terminal metadata provided by the trusted local adapter, not model text.
 * @api
 */
enum ProviderOutcome: string
{
    case Completed = 'completed';
    case Refused = 'refused';
    case Incomplete = 'incomplete';
}
