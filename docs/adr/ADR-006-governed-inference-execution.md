# ADR-006: Governed Inference Execution Outside BoundedChatModel

- **Status:** Candidate (pending CI and DevKit verification; not admitted)
- **Date:** 2026-12-27
- **Issue:** AI-003

## Context

`BoundedChatModel` enforces the P1 four-gate structured chat boundary without touching persistence, SQL, or budget state. `DatabaseBudgetStore` manages transactional reservation and settlement independently.

Without an official composition layer, callers could invoke `BoundedChatModel` directly while bypassing mandatory budget reservation or mishandling post-dispatch timeouts, interrupted streams, or invalid responses with known provider charges.

## Decision

1. **Port boundary:** Introduce `KaririCode\AI\Platform\Contract\BudgetStore` so governed execution depends on a capability port, never on SQL or `DatabaseBudgetStore`. `DatabaseBudgetStore` implements `BudgetStore`.
2. **External composition:** Keep `BoundedChatModel` untouched. Introduce `KaririCode\AI\Platform\Governance\GovernedInferenceExecutor`, `DispatchOutcome`, `GovernedResult`, and `SettlementStatus`.
3. **Transaction boundary:** `reserve` executes in one short transaction before calling `$dispatch`. `$dispatch` executes outside any database transaction. `settle` (`commit`, `release`, or `hold`) executes in a separate short transaction afterward.
4. **Crash recovery between dispatch and settlement:** If `settle()` throws (e.g. `BudgetStorageException`), the exception propagates without releasing the reservation. The row remains durably `reserved` so any subsequent retry of the same attempt returns `BudgetDecision::Replay` and never dispatches twice.
5. **Outcome matrix:**

| Outcome | Required behavior |
|---|---|
| Reservation denied / conflict | Do not call provider (`NotDispatched`) |
| Repeat of same attempt (`Replay`) | Do not call provider (`NotDispatched`) |
| Proven no-charge failure | `Release` |
| Inference with known cost | `Commit` cost and return `ChatResult` |
| Timeout / uncaught exception after possible dispatch | `Hold` (never zero) |
| Invalid response with known cost | `Commit` cost and reject response (`CommittedRejected`) |
| Interrupted stream with unknown cost | `Hold` (never zero) |
| Invalid/negative `actualMicros` on commit outcome | Fail closed to `Hold` |

## Independent charge confirmation

Dispatch outcomes are claims. The host supplies a separate ChargeAuthority
that looks up authenticated evidence by reservation, independently of dispatch.
A commit or release must match the full reservation, final state and exact
amount. A confirmed zero charge differs from a release. Missing, conflicting
or unavailable evidence results in a hold, including when no authority is
configured. No provider receipt adapter is admitted by this change.

## Verification Status

| Gate | Status | Notes |
|---|---|---|
| `php -l` / PHPUnit / PHPStan / Psalm | `NOT_RUN` | Historical baseline before the charge authority change |
| DevKit `kcode complexity` / mutation / `perf-cachegrind` | `NOT_RUN` | Pending CI execution |
| PostgreSQL / MariaDB integration test | `NOT_RUN` | Pending CI / DB environment |

## Consequences

- `BoundedChatModel` remains free of persistence coupling.
- Unknown charges are never coerced to zero.
- Admission remains blocked until CI and DevKit gates pass.
