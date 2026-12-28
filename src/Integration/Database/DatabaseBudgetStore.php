<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Integration\Database;

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\BudgetLedger;
use KaririCode\AI\Platform\Budget\BudgetState;
use KaririCode\AI\Platform\Budget\InvocationBudget;
use KaririCode\AI\Platform\Budget\Reservation;
use KaririCode\AI\Platform\Contract\BudgetStore;
use KaririCode\AI\Platform\Contract\ChargeAuthority;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\AI\Platform\Streaming\StreamUsage;
use KaririCode\AI\Platform\Streaming\TerminalUsage;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Enum\ParameterType;

/**
 * One dedicated writer connection per operation. The host binds the authenticated
 * tenant and verifies settlement evidence. Dispatch only after a new reservation
 * returns Apply. Never dispatch on replay or uncertain storage outcome.
 *
 * @internal
 */
final readonly class DatabaseBudgetStore implements BudgetStore
{
    public function __construct(private Connection $connection) {}

    /**
     * After dispatch, persist the unknown charge before consuming correlated
     * usage. Only the first transition may emit counts. A rejected collector
     * cannot roll back the hold. No token count authorizes settlement.
     *
     * @phpstan-impure
     */
    public function finishStream(
        string $authenticatedTenant,
        #[\SensitiveParameter]
        Reservation $reservation,
        StreamUsage $stream,
    ): TerminalUsage|BudgetDecision {
        $decision = $this->apply($authenticatedTenant, BudgetEntry::hold($reservation));

        return BudgetDecision::Apply === $decision ? $stream->finish() : $decision;
    }

    /** @phpstan-impure */
    #[\Override]
    public function apply(string $authenticatedTenant, #[\SensitiveParameter] BudgetEntry $next): BudgetDecision
    {
        if ($authenticatedTenant !== $next->reservation->scope->tenant) {
            return BudgetDecision::Denied;
        }

        try {
            if ($this->connection->isTransactionActive()) {
                return BudgetDecision::Denied;
            }

            return self::confirmed($this->connection->transactional(
                fn(Connection $writer): BudgetDecision => $this->locked($writer, $next),
            ));
        } catch (\Throwable) {
            throw BudgetStorageException::unconfirmed();
        }
    }

    /** Resolve an existing hold without dispatch or any external call inside the transaction. */
    public function reconcile(string $authenticatedTenant, Reservation $reservation, ChargeAuthority $authority): BudgetDecision
    {
        if ($authenticatedTenant !== $reservation->scope->tenant || $this->connection->isTransactionActive()) {
            return BudgetDecision::Denied;
        }

        try {
            $entry = $authority->confirmed($reservation);
            if (null === $entry || !$entry->isFinal() || !$reservation->matches($entry->reservation)) {
                return BudgetDecision::Denied;
            }

            return self::confirmed($this->connection->transactional(
                fn(Connection $writer): BudgetDecision => $this->locked(writer: $writer, next: $entry, heldOnly: true),
            ));
        } catch (\Throwable) {
            throw BudgetStorageException::unconfirmed();
        }
    }

    private static function confirmed(mixed $result): BudgetDecision
    {
        return $result instanceof BudgetDecision ? $result : throw BudgetStorageException::unconfirmed();
    }

    private function locked(Connection $writer, BudgetEntry $next, bool $heldOnly = false): BudgetDecision
    {
        $request = $next->reservation;
        $tenant = $request->scope->tenant;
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
        $row = $writer->executeQuery('SELECT tenant_id, reservation_id, invocation_id, attempt_id, currency, price_revision, ceiling_micros, state, actual_micros FROM kc_ai_reservation WHERE tenant_id = ? AND reservation_id = ?', [$tenant, $request->key->id])->fetchAssociative();
        if (false === $row && $this->attemptExists($writer, $next)) {
            return BudgetDecision::Conflict;
        }
        $current = false === $row ? null : StoredBudget::entry($row);
        if ($heldOnly && $current?->state === BudgetState::Reserved) {
            return BudgetDecision::Denied;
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

    private function attemptExists(Connection $writer, BudgetEntry $next): bool
    {
        if (BudgetState::Reserved !== $next->state) {
            return false;
        }

        $r = $next->reservation;
        return false !== $writer->executeQuery(
            'SELECT reservation_id FROM kc_ai_reservation WHERE tenant_id = ? AND invocation_id = ? AND attempt_id = ?',
            [$r->scope->tenant, $r->key->invocation, $r->key->attempt],
        )->fetchAssociative();
    }


    private function invocationAdmits(Connection $writer, BudgetEntry $next): bool
    {
        if (BudgetState::Reserved !== $next->state) {
            return true;
        }

        $r = $next->reservation;
        $policy = $writer->executeQuery(
            'SELECT currency, price_revision, limit_micros FROM kc_ai_invocation_budget WHERE tenant_id = ? AND invocation_id = ?',
            [$r->scope->tenant, $r->key->invocation],
        )->fetchAssociative();
        if (false === $policy) {
            return true;
        }
        if (($policy['currency'] ?? null) !== $r->scope->currency || ($policy['price_revision'] ?? null) !== $r->scope->priceRevision) {
            return false;
        }

        $rows = $writer->executeQuery(
            'SELECT state, ceiling_micros, actual_micros FROM kc_ai_reservation WHERE tenant_id = ? AND invocation_id = ?',
            [$r->scope->tenant, $r->key->invocation],
        )->iterateAssociative();
        $exposure = self::exposureOf($rows);

        return null !== $exposure && (new InvocationBudget(StoredBudget::amount($policy['limit_micros'] ?? null), $exposure))->admits($r->ceiling);
    }

    /** @param iterable<array<string, mixed>> $rows */
    private static function exposureOf(iterable $rows): ?int
    {
        $total = 0;
        foreach ($rows as $row) {
            $amount = match (StoredBudget::state($row['state'] ?? null)) {
                BudgetState::Reserved, BudgetState::HeldUnknown => StoredBudget::amount($row['ceiling_micros'] ?? null),
                BudgetState::Committed => StoredBudget::amount($row['actual_micros'] ?? null),
                BudgetState::Released => 0,
            };
            if ($amount > PHP_INT_MAX - $total) {
                return null;
            }
            $total += $amount;
        }

        return $total;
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
