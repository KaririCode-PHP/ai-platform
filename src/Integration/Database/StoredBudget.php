<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Integration\Database;

use KaririCode\AI\Platform\Enum\BudgetState;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\AI\Platform\Exception\CorruptRecordException;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\BudgetScope;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\ReservationKey;
use KaririCode\Database\Contract\Connection;

/**
 * Reads rows of the budget tables. A value that this library never writes is a failure: it is neither converted nor
 * replaced by a default.
 *
 * @internal
 */
final readonly class StoredBudget
{
    private function __construct() {}

    /** @return array<string, mixed>|null the row of a reservation, before anything is known about its values */
    public static function row(Connection $connection, Reservation $reservation): ?array
    {
        try {
            $row = $connection->executeQuery(
                'SELECT tenant_id, reservation_id, invocation_id, attempt_id, request_digest, currency, price_revision, ceiling_micros, state, actual_micros FROM kc_ai_reservation WHERE tenant_id = ? AND reservation_id = ?',
                [$reservation->scope->tenant, $reservation->key->id],
            )->fetchAssociative();
        } catch (\Throwable $error) {
            throw BudgetStorageException::unreadable($error);
        }

        return false === $row ? null : $row;
    }

    public static function amount(mixed $value): int
    {
        return \is_int($value) && $value >= 0 ? $value : throw CorruptRecordException::unexpectedValue();
    }

    public static function flag(mixed $value): bool
    {
        return match ($value) {
            0 => false,
            1 => true,
            default => throw CorruptRecordException::unexpectedValue(),
        };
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
        // A column that is not there differs from one that holds null.
        if (!\array_key_exists('actual_micros', $row) || (BudgetState::Committed !== $state && null !== $row['actual_micros'])) {
            throw CorruptRecordException::amountOfAnotherState();
        }

        return match ($state) {
            BudgetState::Reserved => BudgetEntry::reserve($reservation),
            BudgetState::HeldUnknown => BudgetEntry::hold($reservation),
            BudgetState::Released => BudgetEntry::release($reservation),
            BudgetState::Committed => BudgetEntry::commit($reservation, $row['actual_micros']) ?? throw CorruptRecordException::amountOfAnotherState(),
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
        ) ?? throw CorruptRecordException::impossibleName();
    }

    private static function state(mixed $value): BudgetState
    {
        return BudgetState::tryFrom(self::text($value)) ?? throw CorruptRecordException::unexpectedValue();
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) && '' !== $value ? $value : throw CorruptRecordException::unexpectedValue();
    }
}
