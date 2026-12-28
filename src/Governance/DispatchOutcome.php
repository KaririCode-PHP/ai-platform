<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Governance;

use KaririCode\AI\Platform\Chat\ChatResult;

/**
 * Classified outcome returned by a governed provider dispatch closure (AI-003).
 * Unknown charges are never coerced to zero.
 *
 * Preconditions: actual costs are non-negative micro-units; a negative one is
 * held.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Chat\ChatResult;
 * use KaririCode\AI\Platform\Chat\StructuredValue;
 * use KaririCode\AI\Platform\Governance\DispatchOutcome;
 * use KaririCode\AI\Platform\Governance\SettlementStatus;
 * use KaririCode\Serializer\ValueObject\JsonObject;
 *
 * $answer = StructuredValue::fromDecoded(new JsonObject(['quantity' => 3]));
 * $outcome = DispatchOutcome::knownCharge(ChatResult::completed($answer), actualMicros: 1_200);
 * assert($outcome->target === SettlementStatus::Committed && $outcome->actualMicros === 1_200);
 *
 * // after a timeout the provider may have charged: the cost stays unknown, not zero
 * assert(DispatchOutcome::uncertainCharge()->actualMicros === null);
 * ```
 *
 * References: KC-AI-010-R09, R10; ADR-006.
 *
 * @api
 */
final readonly class DispatchOutcome
{
    private function __construct(
        public SettlementStatus $target,
        public ?ChatResult $result,
        public ?int $actualMicros,
    ) {}

    public static function knownCharge(ChatResult $result, int $actualMicros): self
    {
        return new self(SettlementStatus::Committed, $result, $actualMicros);
    }

    public static function rejectedWithKnownCharge(int $actualMicros): self
    {
        return new self(SettlementStatus::CommittedRejected, null, $actualMicros);
    }

    /** Use only when absence of a provider charge is proven (e.g. pre-dispatch failure). */
    public static function noChargeConfirmed(): self
    {
        return new self(SettlementStatus::Released, null, null);
    }

    /** Use for post-dispatch timeouts, interrupted streams, or any unknown cost. */
    public static function uncertainCharge(): self
    {
        return new self(SettlementStatus::HeldUnknown, null, null);
    }
}
