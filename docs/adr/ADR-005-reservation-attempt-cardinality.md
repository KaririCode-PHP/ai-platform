# ADR-005: Invocation-to-Attempt Reservation Cardinality (1:N)

- **Status:** Candidate (pending CI and multi-engine verification; not admitted)
- **Date:** 2026-12-27
- **Issue:** AI-002

## Context

`kc_ai_reservation` previously enforced `PRIMARY KEY (tenant_id, reservation_id)` while storing `invocation_id VARCHAR(128) NOT NULL` without any uniqueness constraint or explicit attempt identifier. Under that schema, two distinct reservation rows (`r1`, `r2`) could both reference the same `(tenant_id, invocation_id)` simultaneously.

Per `docs/how-to/conformance-blueprint.md` (correction `C-07`), an invocation may require a new attempt after reconciliation, and every new attempt must pass authorization and budget checks independently.

## Decision

1. **Cardinality:** One invocation maps to one or more explicit attempts (`1:N`). Each `(tenant_id, invocation_id, attempt_id)` tuple maps to at most one reservation row.
2. **Domain model:** Introduce the `readonly` Parameter Object `ReservationKey(string $id, string $invocation, string $attempt)` so `Reservation::create(BudgetScope $scope, ReservationKey $key, mixed $ceiling)` stays at 3 parameters (within KaririCode Specification §13 limit `parameters <= 4`).
3. **Persistence contract:** Add `attempt_id VARCHAR(128) NOT NULL` and `UNIQUE (tenant_id, invocation_id, attempt_id)` to `resources/database/budget.sql`. Provide a non-destructive backfill migration at `resources/database/migrations/20261227_add_reservation_attempt_id.sql` that populates `attempt_id = reservation_id` for legacy rows.
4. **Atomicity and conflict handling:** `DatabaseBudgetStore::locked()` checks `attemptExists()` inside the same transaction already serialized by `UPDATE kc_ai_budget SET blocked = blocked WHERE tenant_id = ?`. If a new reservation ID reuses an existing `(tenant_id, invocation_id, attempt_id)`, the store returns `BudgetDecision::Conflict`. Replaying the identical `(reservation_id, invocation_id, attempt_id)` continues to return `BudgetDecision::Replay`. If a concurrent database error or unique-constraint violation still occurs, `DatabaseBudgetStore::apply()` fails closed by throwing `BudgetStorageException::unconfirmed()` without exposing SQL details.

## Verification Status

| Gate | Status | Notes |
|---|---|---|
| SQLite `:memory:` DDL check (`r1/a1` ok, `r2/a2` ok, `r3/a1` rejected) | `PASS` | Executed locally via Python `sqlite3` with `PRAGMA foreign_keys = ON` |
| `php -l` / PHPUnit / PHPStan / Psalm | `NOT_RUN` | PHP binary unavailable in local sandbox; verify in CI |
| DevKit `kcode complexity` / mutation / `perf-cachegrind` | `NOT_RUN` | Pending CI execution |
| PostgreSQL live concurrency & migration test | `NOT_RUN` | Pending CI / DB environment |
| MariaDB live concurrency & migration test | `NOT_RUN` | Pending CI / DB environment |

## Consequences

- Callers must supply an explicit, non-empty UTF-8 `attempt` identifier (<= 128 chars, no NUL bytes) via `ReservationKey`.
- Existing database rows require running `resources/database/migrations/20261227_add_reservation_attempt_id.sql` before enabling the updated schema.
- Admission remains blocked until CI, PostgreSQL, MariaDB, and DevKit gates pass.
