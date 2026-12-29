<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Integration\Database;

use KaririCode\AI\Platform\Enum\BudgetState;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\BudgetScope;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\ReservationKey;

/** Reject missing, coerced or out-of-range database fields. @internal */
final class StoredBudget
{
    private static function state(mixed $value): BudgetState
    {
        return BudgetState::tryFrom(self::text($value)) ?? throw BudgetStorageException::unconfirmed();
    }

    public static function amount(mixed $value): int
    {
        if (!\is_int($value) || $value < 0) {
            throw BudgetStorageException::unconfirmed();
        }

        return $value;
    }

    public static function flag(mixed $value): bool
    {
        return match ($value) {
            0 => false,
            1 => true,
            default => throw BudgetStorageException::unconfirmed(),
        };
    }

    private static function text(mixed $value): string
    {
        if (!\is_string($value) || '' === $value) {
            throw BudgetStorageException::unconfirmed();
        }

        return $value;
    }

    /** @param array<string, mixed> $row */
    public static function scope(array $row): BudgetScope
    {
        return new BudgetScope(
            tenant: self::text($row['tenant_id'] ?? null),
            currency: self::text($row['currency'] ?? null),
            priceRevision: self::text($row['price_revision'] ?? null),
        );
    }

    /** @param array<string, mixed> $row */
    public static function entry(array $row): BudgetEntry
    {
        $reservation = self::reservation($row);
        $state = self::state($row['state'] ?? null);
        if (!\array_key_exists('actual_micros', $row) || (BudgetState::Committed !== $state && null !== $row['actual_micros'])) {
            throw BudgetStorageException::unconfirmed();
        }

        return match ($state) {
            BudgetState::Reserved => BudgetEntry::reserve($reservation),
            BudgetState::HeldUnknown => BudgetEntry::hold($reservation),
            BudgetState::Released => BudgetEntry::release($reservation),
            BudgetState::Committed => BudgetEntry::commit($reservation, $row['actual_micros']) ?? throw BudgetStorageException::unconfirmed(),
        };
    }

    /** @param array<string, mixed> $row */
    private static function reservation(array $row): Reservation
    {
        return Reservation::create(
            scope: self::scope($row),
            key: new ReservationKey(
                id: self::text($row['reservation_id'] ?? null),
                invocation: self::text($row['invocation_id'] ?? null),
                attempt: self::text($row['attempt_id'] ?? null),
            ),
            ceiling: self::amount($row['ceiling_micros'] ?? null),
        ) ?? throw BudgetStorageException::unconfirmed();
    }
}
