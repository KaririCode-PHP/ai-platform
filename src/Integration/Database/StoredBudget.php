<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Integration\Database;

use KaririCode\AI\Platform\Enum\BudgetState;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\AI\Platform\Exception\CorruptRecordException;
use KaririCode\AI\Platform\Exception\InvalidReservationException;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\BudgetScope;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\ReservationKey;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Enum\ParameterType;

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

    /**
     * The open reservations of a tenant that were made before a moment, the oldest first.
     *
     * @param array{int, int} $page how many of them, and how many before these are left out
     *
     * @return array<int, array<string, mixed>>
     */
    public static function openRows(Connection $connection, string $tenant, int $before, array $page): array
    {
        try {
            return $connection->executeQuery(
                sql: "SELECT tenant_id, reservation_id, invocation_id, attempt_id, currency, price_revision, ceiling_micros, state, actual_micros FROM kc_ai_reservation WHERE tenant_id = ? AND state IN ('reserved', 'held_unknown') AND reserved_at < ? ORDER BY reserved_at, reservation_id LIMIT ? OFFSET ?",
                params: [$tenant, $before, ...$page],
                types: [1 => ParameterType::INTEGER->value, 2 => ParameterType::INTEGER->value, 3 => ParameterType::INTEGER->value],
            )->fetchAllAssociative();
        } catch (\Throwable $error) {
            throw BudgetStorageException::unreadable($error);
        }
    }

    /**
     * The connection counts only what was begun through it. The session knows the rest: a BEGIN that ran as a statement, a
     * transaction of the PDO handle, and MySQL with autocommit off, where a statement begins one by itself. PDO says the
     * same of a PostgreSQL session that was lost. That one answers no ping, and the next statement tells the reason.
     */
    public static function isInTransaction(Connection $connection): bool
    {
        $session = $connection->nativeConnection();

        return $connection->isTransactionActive() || ($session instanceof \PDO && $session->inTransaction() && $connection->ping());
    }

    /** Microseconds since 1970 in UTC. */
    public static function micros(\DateTimeImmutable $at): int
    {
        return (int) $at->format('Uu');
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
        try {
            return new BudgetScope(
                tenant: self::text($row['tenant_id'] ?? null),
                currency: self::text($row['currency'] ?? null),
                priceRevision: self::text($row['price_revision'] ?? null),
            );
        } catch (InvalidReservationException $wrong) {
            throw CorruptRecordException::impossibleName($wrong);
        }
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
            BudgetState::Committed => BudgetEntry::commit($reservation, self::amount($row['actual_micros'] ?? throw CorruptRecordException::amountOfAnotherState())),
        };
    }

    /** @param array<string, mixed> $row */
    private static function reservation(array $row): Reservation
    {
        return new Reservation(scope: self::scope($row), key: self::key($row), ceiling: self::amount($row['ceiling_micros'] ?? null));
    }

    /** @param array<string, mixed> $row */
    private static function key(array $row): ReservationKey
    {
        try {
            return new ReservationKey(
                id: self::text($row['reservation_id'] ?? null),
                invocation: self::text($row['invocation_id'] ?? null),
                attempt: self::text($row['attempt_id'] ?? null),
            );
        } catch (InvalidReservationException $wrong) {
            throw CorruptRecordException::impossibleName($wrong);
        }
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
