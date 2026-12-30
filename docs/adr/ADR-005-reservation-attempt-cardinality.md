# ADR-005: Invocation-to-Attempt Reservation Cardinality (1:N)

- **Status:** Candidate (pending CI, multi-engine verification, and open blockers below; not admitted)
- **Date:** 2026-12-27
- **Issue:** AI-002

## Context

`kc_ai_reservation` previously enforced `PRIMARY KEY (tenant_id, reservation_id)` while storing `invocation_id VARCHAR(128) NOT NULL` without any uniqueness constraint or explicit attempt identifier. Under that schema, two distinct reservation rows (`r1`, `r2`) could both reference the same `(tenant_id, invocation_id)` simultaneously.

Per `docs/how-to/conformance-blueprint.md` (correction `C-07`), an invocation may require a new attempt after reconciliation, and every new attempt must pass authorization and budget checks independently.

## Decision

1. **Cardinality:** One invocation maps to one or more explicit attempts (`1:N`). Each `(tenant_id, invocation_id, attempt_id)` tuple maps to at most one reservation row.
2. **Domain model:** Introduce the `readonly` Parameter Object `ReservationKey(string $id, string $invocation, string $attempt)` so `Reservation::create(BudgetScope $scope, ReservationKey $key, mixed $ceiling)` stays at 3 parameters (within KaririCode Specification §13 limit `parameters <= 4`).
3. **Executable engine-specific migrations:** Provide executable, non-destructive backfill migrations enforcing `NOT NULL` and `UNIQUE (tenant_id, invocation_id, attempt_id)`:
   - `resources/database/migrations/20261227_add_reservation_attempt_id.postgresql.sql`
   - `resources/database/migrations/20261227_add_reservation_attempt_id.mariadb.sql`
   - `resources/database/migrations/20261227_add_reservation_attempt_id.sqlite.sql`
4. **Atomicity and conflict handling:** `DatabaseBudgetStore::locked()` checks `attemptExists()` via `fetchAssociative()` (avoiding Psalm `MixedAssignment`) inside the same transaction serialized by `UPDATE kc_ai_budget SET blocked = blocked WHERE tenant_id = ?`. If a new reservation ID reuses an existing `(tenant_id, invocation_id, attempt_id)`, the store returns `BudgetDecision::Conflict`. Replaying the identical `(reservation_id, invocation_id, attempt_id)` continues to return `BudgetDecision::Replay`. Unexpected database errors fail closed with `BudgetStorageException::unconfirmed()`.

## Open Engineering Blockers (Before Admission)

1. **MariaDB no-op `UPDATE` affected-row semantics:** `UPDATE kc_ai_budget SET blocked = blocked WHERE tenant_id = ?` assumes `executeStatement()` returns `1` for an existing tenant row. On MySQL/MariaDB without `FOUND_ROWS` semantics, unchanged rows can return `0` and deny valid accounts. Must be verified against the actual `kariricode/database` MariaDB driver configuration.
2. **Cumulative invocation-level budget cap:** `BudgetLedger` enforces tenant-level aggregate limits only. With `1:N` attempts, an explicit per-invocation cumulative ceiling (enforced under concurrent retries) must be designed and tested before production admission.

## Verification Status

| Gate | Status | Notes |
|---|---|---|
| SQLite `:memory:` DDL check (`r1/a1` ok, `r2/a2` ok, `r3/a1` rejected) | `PASS` | Executed locally with `PRAGMA foreign_keys = ON` |
| SQLite executable migration (backfill + `NOT NULL` + `UNIQUE`) | `PASS` | Executed locally against legacy rows |
| `composer audit` / `cs-fixer` / `phpstan` / `phpunit` | `PASS` (CI) | Verified on PR #13 prior to Psalm fix |
| `psalm` | `PENDING` (CI) | Re-running after `fetchAssociative()` fix |
| PostgreSQL / MariaDB live migration, concurrency & `FOUND_ROWS` test | `NOT_RUN` | Pending DB environment |
| Cumulative invocation-level cap | `NOT_IMPLEMENTED` | Tracked blocker before admission |

## Consequences

- Callers must supply an explicit, non-empty UTF-8 `attempt` identifier (<= 128 chars, no NUL bytes) via `ReservationKey`.
- Admission remains blocked until CI, PostgreSQL, MariaDB, and open engineering blockers are resolved.
