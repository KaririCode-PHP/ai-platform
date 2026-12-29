<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Integration\Database;

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\BudgetLedger;
use KaririCode\AI\Platform\Budget\BudgetState;
use KaririCode\AI\Platform\Budget\Reservation;
use KaririCode\AI\Platform\Contract\BudgetStore;
use KaririCode\AI\Platform\Contract\ChargeAuthority;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Enum\ParameterType;

/**
 * The budget store in PostgreSQL, MySQL, MariaDB or SQLite.
 *
 * Every write first locks the row of the account, so all processes that use one
 * account queue up for a moment and none of them reads a stale balance.
 *
 * Preconditions: the tables of resources/database/budget.sql exist, the account
 * of the tenant is in kc_ai_budget, and the connection writes to the primary
 * server and has no open transaction.
 *
 * Thread-safety: safe between processes. One connection serves one process.
 *
 * Side effects: one short transaction for each method.
 *
 * References: KC-AI-010-R06, R09, R10; ADR-005, ADR-006.
 *
 * @internal
 */
final readonly class DatabaseBudgetStore implements BudgetStore
{
    public function __construct(private Connection $connection) {}

    /** @phpstan-impure */
    #[\Override]
    public function reserve(string $authenticatedTenant, Reservation $reservation): BudgetDecision
    {
        return $this->apply($authenticatedTenant, BudgetEntry::reserve($reservation));
    }

    /** @phpstan-impure */
    #[\Override]
    public function hold(string $authenticatedTenant, Reservation $reservation): BudgetDecision
    {
        return $this->apply($authenticatedTenant, BudgetEntry::hold($reservation));
    }

    /** @phpstan-impure */
    #[\Override]
    public function settle(string $authenticatedTenant, Reservation $reservation, ChargeAuthority $authority): BudgetEntry|BudgetDecision
    {
        if (!$this->serves($authenticatedTenant, $reservation)) {
            return BudgetDecision::Denied;
        }

        // The authority may read a file or call a service, so it is asked before the transaction.
        $evidence = $authority->confirmed($reservation);
        if (null === $evidence || !$evidence->isFinal() || !$evidence->reservation->matches($reservation)) {
            return $this->standing($reservation);
        }

        $decision = $this->apply($authenticatedTenant, $evidence);

        return BudgetDecision::Apply === $decision || BudgetDecision::Replay === $decision ? $evidence : $decision;
    }

    /** An open transaction of the caller could undo what the caller believes to be stored. */
    private function serves(string $authenticatedTenant, Reservation $reservation): bool
    {
        return $authenticatedTenant === $reservation->scope->tenant && !$this->connection->isTransactionActive();
    }

    private function apply(string $authenticatedTenant, BudgetEntry $next): BudgetDecision
    {
        if (!$this->serves($authenticatedTenant, $next->reservation)) {
            return BudgetDecision::Denied;
        }

        try {
            return self::confirmed($this->connection->transactional(
                fn(Connection $writer): BudgetDecision => $this->locked($writer, $next),
            ));
        } catch (\Throwable) {
            throw BudgetStorageException::unconfirmed();
        }
    }

    /** What the account has now. It is read without the lock, because nothing is decided by it. */
    private function standing(Reservation $reservation): BudgetEntry|BudgetDecision
    {
        try {
            $current = self::find($this->connection, $reservation);
        } catch (\Throwable) {
            throw BudgetStorageException::unconfirmed();
        }

        if (null === $current) {
            return BudgetDecision::Denied;
        }

        return $current->reservation->matches($reservation) ? $current : BudgetDecision::Conflict;
    }

    private static function find(Connection $connection, Reservation $reservation): ?BudgetEntry
    {
        $row = $connection->executeQuery(
            'SELECT tenant_id, reservation_id, invocation_id, attempt_id, currency, price_revision, ceiling_micros, state, actual_micros FROM kc_ai_reservation WHERE tenant_id = ? AND reservation_id = ?',
            [$reservation->scope->tenant, $reservation->key->id],
        )->fetchAssociative();

        return false === $row ? null : StoredBudget::entry($row);
    }

    private static function confirmed(mixed $result): BudgetDecision
    {
        return $result instanceof BudgetDecision ? $result : throw BudgetStorageException::unconfirmed();
    }

    private function locked(Connection $writer, BudgetEntry $next): BudgetDecision
    {
        $tenant = $next->reservation->scope->tenant;
        // Serialize even the first insert across SQLite, PostgreSQL, MySQL, and MariaDB.
        // Do not reject count === 0 here: PdoMySqlDriver does not set PDO::MYSQL_ATTR_FOUND_ROWS,
        // so MySQL/MariaDB return 0 changed rows for a valid locked row. Confirm existence via SELECT.
        $count = $writer->executeStatement('UPDATE kc_ai_budget SET blocked = blocked WHERE tenant_id = ?', [$tenant]);
        if ($count > 1) {
            throw BudgetStorageException::unconfirmed();
        }
        $account = $writer->executeQuery('SELECT tenant_id, currency, price_revision, limit_micros, admission_spent, reserved_micros, blocked FROM kc_ai_budget WHERE tenant_id = ?', [$tenant])->fetchAssociative();
        if (false === $account) {
            return BudgetDecision::Denied;
        }
        $ledger = self::ledgerFromAccount($account);
        $current = self::find($writer, $next->reservation);
        if (null === $current && $this->attemptIsTaken($writer, $next)) {
            return BudgetDecision::Conflict;
        }

        $decision = $ledger->decide($next, $current);
        if (BudgetDecision::Apply === $decision) {
            if (!$this->invocationAdmits($writer, $next)) {
                return BudgetDecision::Denied;
            }
            $this->persist($writer, $next);
            $this->account($writer, $next, $account);
        }

        return $decision;
    }

    /** @param array<string, mixed> $account */
    private static function ledgerFromAccount(array $account): BudgetLedger
    {
        return new BudgetLedger(
            scope: StoredBudget::scope($account),
            limit: StoredBudget::amount($account['limit_micros'] ?? null),
            spent: StoredBudget::amount($account['admission_spent'] ?? null),
            reserved: StoredBudget::amount($account['reserved_micros'] ?? null),
            blocked: self::blocked($account['blocked'] ?? null),
        );
    }

    /** The same attempt under another reservation, or another attempt whose cost is still open (ADR-005). */
    private function attemptIsTaken(Connection $writer, BudgetEntry $next): bool
    {
        if (BudgetState::Reserved !== $next->state) {
            return false;
        }

        $r = $next->reservation;

        return false !== $writer->executeQuery(
            "SELECT reservation_id FROM kc_ai_reservation WHERE tenant_id = ? AND invocation_id = ? AND (attempt_id = ? OR state IN ('reserved', 'held_unknown'))",
            [$r->scope->tenant, $r->key->invocation, $r->key->attempt],
        )->fetchAssociative();
    }

    /** No other attempt is open here, so only the confirmed charges of the earlier ones count. */
    private function invocationAdmits(Connection $writer, BudgetEntry $next): bool
    {
        if (BudgetState::Reserved !== $next->state) {
            return true;
        }

        $r = $next->reservation;
        $limit = $writer->executeQuery(
            'SELECT currency, price_revision, limit_micros FROM kc_ai_invocation_budget WHERE tenant_id = ? AND invocation_id = ?',
            [$r->scope->tenant, $r->key->invocation],
        )->fetchAssociative();
        if (false === $limit) {
            return true;
        }
        if (($limit['currency'] ?? null) !== $r->scope->currency || ($limit['price_revision'] ?? null) !== $r->scope->priceRevision) {
            return false;
        }

        $charges = $writer->executeQuery(
            "SELECT actual_micros FROM kc_ai_reservation WHERE tenant_id = ? AND invocation_id = ? AND state = 'committed'",
            [$r->scope->tenant, $r->key->invocation],
        )->fetchFirstColumn();

        return $r->ceiling <= self::remaining(
            limit: StoredBudget::amount($limit['limit_micros'] ?? null),
            charges: \array_map(StoredBudget::amount(...), $charges),
        );
    }

    /**
     * Subtracts instead of adding, so that no sum can overflow. It is negative when nothing is left.
     *
     * @param array<int, int> $charges
     */
    private static function remaining(int $limit, array $charges): int
    {
        foreach ($charges as $charge) {
            $limit -= $charge;
            if ($limit < 0) {
                return -1;
            }
        }

        return $limit;
    }

    private static function blocked(mixed $flag): bool
    {
        return match ($flag) {
            0 => false,
            1 => true,
            default => throw BudgetStorageException::unconfirmed(),
        };
    }

    private static function one(int $count): void
    {
        if (1 !== $count) {
            throw BudgetStorageException::unconfirmed();
        }
    }

    private function persist(Connection $writer, BudgetEntry $next): void
    {
        $r = $next->reservation;
        if (BudgetState::Reserved === $next->state) {
            self::one($writer->executeStatement(
                sql: 'INSERT INTO kc_ai_reservation (tenant_id, reservation_id, invocation_id, attempt_id, currency, price_revision, ceiling_micros, state) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                params: [$r->scope->tenant, $r->key->id, $r->key->invocation, $r->key->attempt, $r->scope->currency, $r->scope->priceRevision, $r->ceiling, $next->state->value],
                types: [6 => ParameterType::INTEGER->value],
            ));

            return;
        }

        self::one($writer->executeStatement(
            sql: 'UPDATE kc_ai_reservation SET state = ?, actual_micros = ? WHERE tenant_id = ? AND reservation_id = ?',
            params: [$next->state->value, $next->actual, $r->scope->tenant, $r->key->id],
            types: [1 => null === $next->actual ? ParameterType::NULL->value : ParameterType::INTEGER->value],
        ));
    }

    /** @param array<string, mixed> $account */
    private function account(Connection $writer, BudgetEntry $next, array $account): void
    {
        $spent = StoredBudget::amount($account['admission_spent'] ?? null);
        $reserved = StoredBudget::amount($account['reserved_micros'] ?? null);
        $held = self::held($next, $reserved);
        // Each immutable actual remains exact. Saturate only the admission counter.
        $cost = $next->actual ?? 0;
        $overflow = $cost > PHP_INT_MAX - $spent;
        $wasBlocked = self::blocked($account['blocked'] ?? null);
        $blocked = $wasBlocked || $next->overrun() || $overflow;
        $total = $overflow ? PHP_INT_MAX : $spent + $cost;
        // Drivers may report zero changed rows on a no-op. Keep the tenant
        // lock and require exactly one affected row for every actual change.
        if ([$spent, $reserved, $wasBlocked] === [$total, $held, $blocked]) {
            return;
        }

        $integer = ParameterType::INTEGER->value;
        self::one($writer->executeStatement(
            sql: 'UPDATE kc_ai_budget SET admission_spent = ?, reserved_micros = ?, blocked = ? WHERE tenant_id = ?',
            params: [$total, $held, (int) $blocked, $next->reservation->scope->tenant],
            types: [$integer, $integer, $integer],
        ));
    }

    private static function held(BudgetEntry $next, int $reserved): int
    {
        $ceiling = $next->reservation->ceiling;
        if (BudgetState::Reserved !== $next->state && $reserved < $ceiling) {
            throw BudgetStorageException::unconfirmed();
        }

        return match ($next->state) {
            BudgetState::Reserved => $reserved + $ceiling,
            BudgetState::HeldUnknown => $reserved,
            BudgetState::Committed, BudgetState::Released => $reserved - $ceiling,
        };
    }
}
