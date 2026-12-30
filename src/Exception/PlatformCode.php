<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\CodeBlock;
use KaririCode\Exception\ErrorCode;

/**
 * The codes of the exceptions of this library. A message begins with one, for
 * example "[AIP_5702]".
 *
 * Each exception class has one code. A number keeps its meaning in every version.
 * The library has the numbers from 5700 to 5799 for itself, so it does not share
 * one with another KaririCode package.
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
 * use KaririCode\AI\Platform\Exception\InvalidResponseSchemaException;
 * use KaririCode\AI\Platform\Exception\PlatformCode;
 * use KaririCode\AI\Platform\ValueObject\StringSchema;
 *
 * try {
 *     new StringSchema(minLength: 10, maxLength: 1);
 * } catch (InvalidResponseSchemaException $refused) {
 *     assert($refused->errorCode === PlatformCode::InvalidResponseSchema);
 *     assert(str_starts_with($refused->getMessage(), '[AIP_5701] '));
 * }
 * assert(isset($refused));
 * ```
 *
 * References: ADR-003, ADR-009.
 *
 * @experimental
 */
enum PlatformCode: int implements ErrorCode
{
    case InvalidStructuredResponse = 5700;
    case InvalidResponseSchema = 5701;
    case InvalidProviderResponse = 5702;
    case InvalidSemanticResponse = 5703;
    case InvalidResponsePolicy = 5704;
    case BudgetStorage = 5705;
    case InvalidChatRequest = 5706;
    case CorruptRecord = 5707;
    case OpenTransaction = 5708;
    case InvalidChargeAuthority = 5709;
    case InvalidLimit = 5710;
    case ProviderUnavailable = 5711;
    case ProviderRefused = 5712;
    case ProviderTimeout = 5713;
    case InvalidProviderSetup = 5714;
    case UnusableCompletion = 5715;
    case InvalidReservation = 5716;
    case InvalidCharge = 5717;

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
