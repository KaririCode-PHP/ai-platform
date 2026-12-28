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

## Optional signed billing evidence

Install resources/database/charge-receipts.sql after budget.sql. This internal
profile requires PHP Sodium and a dedicated autocommit writer. The trusted
host pins the raw Ed25519 public key and a stable source identifier for one
provider billing account and environment. The signing key stays outside the
model process. Neither the request nor the dispatch callback chooses the key.

The billing authority independently verifies an authoritative per-attempt
record and maps it to the original dispatch, price revision and reservation.
It signs the exact bytes of ChargeReceipt::message using Serializer CanonicalJson.
Integer micro-units are decimal strings to preserve values above 2^53.
The receipt reference must be stable and unique within the source. Only a
final charge (including zero) or explicit evidence of no charge is admissible.
An aggregate cost bucket, local estimate, token report, timeout or missing
invoice line cannot establish either outcome. This is a host attestation
profile. No native OpenAI or Anthropic receipt format is assumed.

DatabaseChargeAuthority::record verifies the detached signature and original
reservation before persisting an append-only receipt. Restrict table writes to
the trusted ingestion path. Conflicting receipts require investigation. Retain
the source and historical verification key for outstanding reservations.
A separate read verifies the signature again before settlement. After a
connection loss the host can call DatabaseBudgetStore::reconcile with the
authenticated tenant, original reservation and trusted authority. The ledger
checks the held state under its existing lock and returns Replay for an
identical final settlement. A reserved attempt still awaiting dispatch cannot
be settled by this recovery path. No provider call or automatic retry occurs.

The integration tests use ephemeral keys and synthetic evidence. Live provider
correlation, key rotation and operational admission remain open.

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
