<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\CodeBlock;
use KaririCode\Exception\ErrorCode;

/**
 * Stable reserved AI Platform exception codes (ADR-003).
 *
 * @api
 */
enum PlatformCode: int implements ErrorCode
{
    case InvalidStructuredResponse = 5700;
    case InvalidResponseSchema = 5701;
    case InvalidProviderResponse = 5702;
    case InvalidSemanticResponse = 5703;
    case InvalidResponsePolicy = 5704;
    case BudgetStorage = 5705;

    #[\Override]
    public static function prefix(): string
    {
        return 'AIP';
    }

    #[\Override]
    public static function block(): CodeBlock
    {
        return new CodeBlock(5700, 5799);
    }
}
