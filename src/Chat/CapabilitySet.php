<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Chat;

/**
 * Immutable provider capability set (KC-AI-010-R02).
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
 * use KaririCode\AI\Platform\Chat\CapabilitySet;
 * use KaririCode\AI\Platform\Chat\ChatCapability;
 *
 * $capabilities = new CapabilitySet(ChatCapability::StructuredResponse);
 *
 * assert($capabilities->supports(ChatCapability::StructuredResponse));
 * assert(!(new CapabilitySet())->supports(ChatCapability::StructuredResponse));
 * ```
 *
 * References: KC-AI-010-R02.
 *
 * @api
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
