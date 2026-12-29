<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

/**
 * What the billing process states about one reservation: the amount that the provider charged, or that it charged nothing.
 *
 * A receipt alone proves nothing, because anybody can make one. It counts when its signature is the one of the billing
 * process that the application trusts.
 *
 * Preconditions: `forEntry()` returns null unless the entry is a charge or a release, and the reference has 1 to 255
 * letters, digits, dots, underscores, colons, slashes or hyphens of ASCII.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\ValueObject\BudgetEntry;
 * use KaririCode\AI\Platform\ValueObject\BudgetScope;
 * use KaririCode\AI\Platform\ValueObject\ChargeReceipt;
 * use KaririCode\AI\Platform\ValueObject\Reservation;
 * use KaririCode\AI\Platform\ValueObject\ReservationKey;
 *
 * $reservation = Reservation::create(
 *     scope: new BudgetScope(tenant: 'acme', currency: 'USD', priceRevision: '2026-12'),
 *     key: new ReservationKey(id: 'question-7-attempt-1', invocation: 'question-7', attempt: 'attempt-1'),
 *     ceiling: 5_000,
 * );
 *
 * assert(ChargeReceipt::forEntry(BudgetEntry::commit($reservation, 1_200), reference: 'receipt-42') !== null);
 * assert(ChargeReceipt::forEntry(BudgetEntry::hold($reservation), reference: 'receipt-42') === null);
 * ```
 *
 * References: KC-AI-010-R09; ADR-006.
 *
 * @experimental
 */
final readonly class ChargeReceipt
{
    private function __construct(public BudgetEntry $entry, public string $reference) {}

    public static function forEntry(BudgetEntry $entry, string $reference): ?self
    {
        if (!$entry->isFinal() || 1 !== preg_match('/\A[A-Za-z0-9._:\/-]{1,255}\z/', $reference)) {
            return null;
        }

        return new self($entry, $reference);
    }
}
