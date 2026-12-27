<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Governance;

use KaririCode\AI\Platform\Chat\ChatResult;

/**
 * Classified outcome returned by a governed provider dispatch closure (AI-003).
 * Unknown charges are never coerced to zero.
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
