<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Exception\InvalidChargeException;

/**
 * What the billing process states about one reservation: the amount that the provider charged, or that it charged nothing.
 *
 * A receipt alone proves nothing, because anybody can make one. It counts when its signature is the one of the billing
 * process that the application trusts.
 *
 * Preconditions: the entry is a charge or a release. The reference has 1 to 255 letters, digits, dots, underscores,
 * colons, slashes or hyphens of ASCII.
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
 * $reservation = new Reservation(
 *     scope: new BudgetScope(tenant: 'acme', currency: 'USD', priceRevision: '2026-12'),
 *     key: new ReservationKey(id: 'question-7-attempt-1', invocation: 'question-7', attempt: 'attempt-1'),
 *     ceiling: 5_000,
 * );
 *
 * $charged = ChargeReceipt::forEntry(BudgetEntry::commit($reservation, 1_200), reference: 'receipt-42');
 * $nothing = ChargeReceipt::forEntry(BudgetEntry::release($reservation), reference: 'receipt-43');
 *
 * assert($charged->entry->actual === 1_200 && $nothing->entry->actual === null);
 * ```
 *
 * References: KC-AI-010-R09; ADR-006.
 *
 * @experimental
 */
final readonly class ChargeReceipt
{
    private function __construct(public BudgetEntry $entry, public string $reference) {}

    /** @throws InvalidChargeException the entry is still open, or the reference has another form */
    public static function forEntry(BudgetEntry $entry, string $reference): self
    {
        if (!$entry->isFinal()) {
            throw InvalidChargeException::stillOpen();
        }
        if (1 !== preg_match('/\A[A-Za-z0-9._:\/-]{1,255}\z/', $reference)) {
            throw InvalidChargeException::reference();
        }

        return new self($entry, $reference);
    }
}
