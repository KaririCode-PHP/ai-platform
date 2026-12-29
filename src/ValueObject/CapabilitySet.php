<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Enum\ChatCapability;

/**
 * What a provider can do. BoundedChatModel asks for it before it sends anything.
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
 * $capabilities = new CapabilitySet(ChatCapability::StructuredResponse);
 *
 * assert($capabilities->supports(ChatCapability::StructuredResponse));
 * assert(!(new CapabilitySet())->supports(ChatCapability::StructuredResponse));
 * ```
 *
 * References: KC-AI-010-R02.
 *
 * @experimental
 */
final readonly class CapabilitySet
{
    /** @var array<array-key, ChatCapability> */
    private array $capabilities;

    public function __construct(ChatCapability ...$capabilities)
    {
        $this->capabilities = $capabilities;
    }

    public function supports(ChatCapability $capability): bool
    {
        return \in_array(needle: $capability, haystack: $this->capabilities, strict: true);
    }
}
