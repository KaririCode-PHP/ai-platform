<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Enum;

/**
 * What a request needs from its provider. Structured answers are the only
 * capability of this version.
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
 * use KaririCode\AI\Platform\Enum\ChatCapability;
 * use KaririCode\AI\Platform\ValueObject\CapabilitySet;
 *
 * $textOnly = new CapabilitySet();   // a model that cannot follow a schema
 *
 * assert(!$textOnly->supports(ChatCapability::StructuredResponse));
 * assert(ChatCapability::from('structured_response') === ChatCapability::StructuredResponse);
 * ```
 *
 * References: KC-AI-010-R02; ADR-004, ADR-007.
 *
 * @experimental
 */
enum ChatCapability: string
{
    case StructuredResponse = 'structured_response';
}
