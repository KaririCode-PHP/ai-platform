<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Integration\Database;

use KaririCode\AI\Platform\Contract\BudgetStore;
use KaririCode\AI\Platform\Contract\ChargeAuthority;
use KaririCode\AI\Platform\Core\BudgetLedger;
use KaririCode\AI\Platform\Enum\BudgetDecision;
use KaririCode\AI\Platform\Enum\BudgetState;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\AI\Platform\Exception\CorruptRecordException;
use KaririCode\AI\Platform\Exception\InvalidLimitException;
use KaririCode\AI\Platform\Exception\OpenTransactionException;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\RequestDigest;
use KaririCode\AI\Platform\ValueObject\Reservation;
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
 * server and has no open transaction, and autocommit is on.
 *
 * Thread-safety: safe between processes. One connection serves one process.
 *
 * Side effects: one short transaction for each method that writes.
 *
 * Example:
 *
 * ```php
 * use Composer\InstalledVersions;
 * use KaririCode\AI\Platform\Enum\BudgetDecision;
 * use KaririCode\AI\Platform\Enum\ChatCapability;
 * use KaririCode\AI\Platform\Integration\Database\DatabaseBudgetStore;
 * use KaririCode\AI\Platform\ValueObject\BudgetScope;
 * use KaririCode\AI\Platform\ValueObject\ChatRequest;
 * use KaririCode\AI\Platform\ValueObject\ObjectSchema;
 * use KaririCode\AI\Platform\ValueObject\RequestDigest;
 * use KaririCode\AI\Platform\ValueObject\Reservation;
 * use KaririCode\AI\Platform\ValueObject\ReservationKey;
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $db = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
 * $tables = InstalledVersions::getInstallPath('kariricode/ai-platform') . '/resources/database/budget.sql';
 * $db->executeStatement((string) file_get_contents($tables));
 * $db->executeStatement("INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros)
 *     VALUES ('acme', 'USD', '2026-12', 1000000)");
 *
 * $store = new DatabaseBudgetStore($db, static fn() => new DateTimeImmutable('2026-12-29 10:00 UTC'));
 * $reservation = new Reservation(new BudgetScope('acme', 'USD', '2026-12'),
 *     new ReservationKey('question-7-attempt-1', 'question-7', 'attempt-1'), 5_000);
 * $question = RequestDigest::of(new ChatRequest('Is invoice 42 paid?',
 *     ChatCapability::StructuredResponse, new ObjectSchema([])));
 *
 * $decision = $store->reserve('acme', $reservation, $question);
 * assert($decision === BudgetDecision::Apply);
 *
 * // This process dies during the call. Another one looks for what is still open.
 * $open = $store->unresolved('acme', new DateTimeImmutable('2026-12-29 10:05 UTC'), limit: 100);
 * assert(count($open) === 1 && $open[0]->key->id === 'question-7-attempt-1');
 * ```
 *
 * References: KC-AI-010-R06, R09, R10; ADR-005, ADR-006.
 *
 * @experimental
 */
final readonly class DatabaseBudgetStore implements BudgetStore
{
    /** The longest list that unresolved() gives. */
    public const int MAX_UNRESOLVED = 1_000;

    /** @param \Closure(): \DateTimeImmutable $now the clock of your application, which a test can stop */
    public function __construct(private Connection $connection, private \Closure $now) {}

    /** @phpstan-impure */
    #[\Override]
    public function reserve(string $authenticatedTenant, Reservation $reservation, RequestDigest $request): BudgetDecision
    {
        return $this->write(
            tenant: $authenticatedTenant,
            reservation: $reservation,
            work: fn(Connection $writer): BudgetDecision => $this->admit(writer: $writer, reservation: $reservation, request: $request),
        );
    }

    /** @phpstan-impure */
    #[\Override]
    public function hold(string $authenticatedTenant, Reservation $reservation): BudgetDecision
    {
        return $this->book($authenticatedTenant, BudgetEntry::hold($reservation));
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

        $decision = $this->book($authenticatedTenant, $evidence);

        return BudgetDecision::Apply === $decision || BudgetDecision::Replay === $decision ? $evidence : $decision;
    }

    /**
     * The reservations of a tenant whose cost is still open, the oldest first: the bill is late, or the process that
     * made the call has died.
     *
     * Take a moment before which every call is over by now. A younger reservation may belong to a call that is running.
     * settle() books a charge at once. Before "nothing was charged", call hold(): it says that the call is over.
     *
     * A call whose cost nobody ever finds out stays at the front of the list. To get past such calls, skip as many as
     * you have looked at and could not settle.
     *
     * @param int $limit 1 to 1,000 reservations
     * @param int $skip how many of the oldest are left out
     *
     * @return list<Reservation>
     *
     * @throws InvalidLimitException the limit is out of its range, or $skip is below zero
     * @throws BudgetStorageException the reservations cannot be read
     * @throws CorruptRecordException one of the rows cannot be right, and a person has to look at it
     */
    public function unresolved(string $authenticatedTenant, \DateTimeImmutable $before, int $limit, int $skip = 0): array
    {
        if ($limit < 1 || $limit > self::MAX_UNRESOLVED) {
            throw InvalidLimitException::unresolvedOutOfRange();
        }
        if ($skip < 0) {
            throw InvalidLimitException::skipBelowZero();
        }

        $open = [];
        $rows = StoredBudget::openRows(connection: $this->connection, tenant: $authenticatedTenant, before: StoredBudget::micros($before), page: [$limit, $skip]);
        foreach ($rows as $row) {
            $reservation = StoredBudget::entry($row)->reservation;
            // A database that ignores case or accents finds the rows of a tenant with a similar name too.
            if ($authenticatedTenant === $reservation->scope->tenant) {
                $open[] = $reservation;
            }
        }

        return $open;
    }

    /** An open transaction of the caller could undo what the caller believes to be stored. */
    private function serves(string $authenticatedTenant, Reservation $reservation): bool
    {
        if (StoredBudget::isInTransaction($this->connection)) {
            throw OpenTransactionException::aroundABudgetStep();
        }

        return $authenticatedTenant === $reservation->scope->tenant;
    }

    private function book(string $tenant, BudgetEntry $next): BudgetDecision
    {
        return $this->write(
            tenant: $tenant,
            reservation: $next->reservation,
            work: fn(Connection $writer): BudgetDecision => $this->change($writer, $next),
        );
    }

    /** @param \Closure(Connection): BudgetDecision $work */
    private function write(string $tenant, Reservation $reservation, \Closure $work): BudgetDecision
    {
        if (!$this->serves($tenant, $reservation)) {
            return BudgetDecision::Denied;
        }

        try {
            return self::decided($this->connection->transactional($work));
        } catch (BudgetStorageException|CorruptRecordException $failure) {
            // The work itself has thrown it, and the transaction was rolled back.
            throw $failure;
        } catch (\Throwable $error) {
            throw BudgetStorageException::unconfirmed($error);
        }
    }

    private static function decided(mixed $result): BudgetDecision
    {
        return $result instanceof BudgetDecision ? $result : throw BudgetStorageException::unconfirmed();
    }

    /** What the account has now. It is read without the lock, because nothing is decided by it. */
    private function standing(Reservation $reservation): BudgetEntry|BudgetDecision
    {
        $row = StoredBudget::row($this->connection, $reservation);
        if (null === $row) {
            return BudgetDecision::Denied;
        }
        $current = StoredBudget::entry($row);

        return $current->reservation->matches($reservation) ? $current : BudgetDecision::Conflict;
    }

    /** Decides about a reservation that may be new. */
    private function admit(Connection $writer, Reservation $reservation, RequestDigest $request): BudgetDecision
    {
        $account = $this->lockedAccount($writer, $reservation->scope->tenant);
        if (null === $account) {
            return BudgetDecision::Denied;
        }
        $row = StoredBudget::row($writer, $reservation);
        // A reservation that exists belongs to its request. A new one needs an invocation without an open attempt.
        $conflict = null === $row ? $this->attemptIsTaken($writer, $reservation) : $row['request_digest'] !== $request->value;
        if ($conflict) {
            return BudgetDecision::Conflict;
        }

        $next = BudgetEntry::reserve($reservation);
        $decision = self::ledgerFromAccount($account)->decide($next, null === $row ? null : StoredBudget::entry($row));
        if (BudgetDecision::Apply === $decision) {
            if (!$this->invocationAdmits($writer, $reservation)) {
                return BudgetDecision::Denied;
            }
            $this->insert(writer: $writer, reservation: $reservation, request: $request);
            $this->account(writer: $writer, next: $next, account: $account);
        }

        return $decision;
    }

    /** Decides about the next state of a reservation that exists. */
    private function change(Connection $writer, BudgetEntry $next): BudgetDecision
    {
        $account = $this->lockedAccount($writer, $next->reservation->scope->tenant);
        $row = StoredBudget::row($writer, $next->reservation);
        if (null === $account || null === $row) {
            return BudgetDecision::Denied;
        }

        $decision = self::ledgerFromAccount($account)->decide($next, StoredBudget::entry($row));
        if (BudgetDecision::Apply === $decision) {
            $this->update($writer, $next);
            $this->account(writer: $writer, next: $next, account: $account);
        }

        return $decision;
    }

    /**
     * Holds the row of the account until the transaction ends, so that even the
     * first insert of two processes cannot happen at the same time.
     *
     * @return array<string, mixed>|null
     */
    private function lockedAccount(Connection $writer, string $tenant): ?array
    {
        // MySQL and MariaDB count changed rows and answer 0 here. The SELECT says whether there is an account.
        $count = $writer->executeStatement('UPDATE kc_ai_budget SET blocked = blocked WHERE tenant_id = ?', [$tenant]);
        if ($count > 1) {
            throw CorruptRecordException::severalAccounts();
        }
        $account = $writer->executeQuery('SELECT tenant_id, currency, price_revision, limit_micros, admission_spent, reserved_micros, blocked FROM kc_ai_budget WHERE tenant_id = ?', [$tenant])->fetchAssociative();

        return false === $account ? null : $account;
    }

    /** @param array<string, mixed> $account */
    private static function ledgerFromAccount(array $account): BudgetLedger
    {
        return new BudgetLedger(
            scope: StoredBudget::scope($account),
            limit: StoredBudget::amount($account['limit_micros'] ?? null),
            spent: StoredBudget::amount($account['admission_spent'] ?? null),
            reserved: StoredBudget::amount($account['reserved_micros'] ?? null),
            blocked: StoredBudget::flag($account['blocked'] ?? null),
        );
    }

    /** The same attempt under another reservation, or another attempt whose cost is still open (ADR-005). */
    private function attemptIsTaken(Connection $writer, Reservation $r): bool
    {
        return false !== $writer->executeQuery(
            "SELECT reservation_id FROM kc_ai_reservation WHERE tenant_id = ? AND invocation_id = ? AND (attempt_id = ? OR state IN ('reserved', 'held_unknown'))",
            [$r->scope->tenant, $r->key->invocation, $r->key->attempt],
        )->fetchAssociative();
    }

    /** No other attempt is open here, so only the confirmed charges of the earlier ones count. */
    private function invocationAdmits(Connection $writer, Reservation $r): bool
    {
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

        // The sum of the charges can leave the range of an integer, so they are taken off one by one. What is left is below
        // zero before that happens, and stays there.
        $left = StoredBudget::amount($limit['limit_micros'] ?? null);
        foreach (\array_map(StoredBudget::amount(...), $charges) as $charge) {
            $left -= $charge;
        }

        return $r->ceiling <= $left;
    }

    private static function one(int $count): void
    {
        if (1 !== $count) {
            throw BudgetStorageException::writeNotKept();
        }
    }

    private function insert(Connection $writer, Reservation $reservation, RequestDigest $request): void
    {
        [$scope, $key] = [$reservation->scope, $reservation->key];
        self::one($writer->executeStatement(
            sql: 'INSERT INTO kc_ai_reservation (tenant_id, reservation_id, invocation_id, attempt_id, request_digest, currency, price_revision, ceiling_micros, state, reserved_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            params: [$scope->tenant, $key->id, $key->invocation, $key->attempt, $request->value, $scope->currency, $scope->priceRevision, $reservation->ceiling, BudgetState::Reserved->value, StoredBudget::micros(($this->now)())],
            types: [7 => ParameterType::INTEGER->value, 9 => ParameterType::INTEGER->value],
        ));
    }

    private function update(Connection $writer, BudgetEntry $next): void
    {
        self::one($writer->executeStatement(
            sql: 'UPDATE kc_ai_reservation SET state = ?, actual_micros = ? WHERE tenant_id = ? AND reservation_id = ?',
            params: [$next->state->value, $next->actual, $next->reservation->scope->tenant, $next->reservation->key->id],
            types: [1 => null === $next->actual ? ParameterType::NULL->value : ParameterType::INTEGER->value],
        ));
    }

    /** @param array<string, mixed> $account */
    private function account(Connection $writer, BudgetEntry $next, array $account): void
    {
        $spent = StoredBudget::amount($account['admission_spent'] ?? null);
        $reserved = StoredBudget::amount($account['reserved_micros'] ?? null);
        $held = self::held($next, $reserved);
        // The charge stays exact in its own row. Only the sum of the account stops at the largest integer.
        $cost = $next->actual ?? 0;
        $overflow = $cost > PHP_INT_MAX - $spent;
        $wasBlocked = StoredBudget::flag($account['blocked'] ?? null);
        $blocked = $wasBlocked || $next->exceedsCeiling() || $overflow;
        $total = $overflow ? PHP_INT_MAX : $spent + $cost;
        // MySQL and MariaDB count changed rows. A write that changes nothing would look like one that was lost.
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
            throw CorruptRecordException::sumBelowAReservation();
        }

        return match ($next->state) {
            BudgetState::Reserved => $reserved + $ceiling,
            BudgetState::HeldUnknown => $reserved,
            BudgetState::Committed, BudgetState::Released => $reserved - $ceiling,
        };
    }
}
