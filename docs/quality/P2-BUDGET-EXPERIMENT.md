# P2 budget transaction experiment

Development evidence for KC-AI-010-R06, R09 and R10. Run
`python3 -O tools/check-budget-ledger.py -v` with Python 3.12 and SQLite.
The six tests use temporary files. Each operation opens a separate connection
and acquires a write transaction before reading the reservation and totals.
Parallel workers meet at a barrier before requesting the write lock.

Two requests for 60 cannot both fit a limit of 100. Identical retries return
a replay outcome. The same key in another tenant belongs to a separate account.
A missing usage report keeps the ceiling reserved, including after reopening
the database. Only a confirmed outcome can settle it. A charge of 21 against
a ceiling of 20 blocks subsequent requests even below the account limit.
The experiment uses unbounded Python integers to compare accumulated costs
above the native integer range. The PHP storage design still needs a policy
for representing and reconciling such totals without truncation.

This is a test oracle. The tenant, pinned price and confirmed events are
synthetic inputs. No authentication, provider receipt validation, distributed
locking or real settlement is implemented. Full runtime requirements remain
NOT_RUN. See the [accounting rules](../accounting-and-streaming.md).

## PHP decision engine

The internal BudgetLedger evaluates a proposed BudgetEntry against the
current row and the account locked by the host. The store must bind its
lookup to the authenticated tenant and reservation ID, preserve the
invocation, currency, price revision and ceiling and commit before dispatch.
Only Apply on a new reservation may start a request. Prior reservations
settle at their pinned revision after catalog changes. A confirmed cost
above the ceiling must block the account even below the tenant limit.
Store each charge intact. Where an aggregate cannot fit a PHP integer, keep
the account blocked and settle outstanding rows using exact storage arithmetic.

The P2 tests are the first consumer. The PHP core has no SQL or networking
dependency. The optional store uses the KaririCode Database connection contract.
Currency membership, authority, provider receipts and operational unblocking
remain host responsibilities. See the [state machine](../how-to/conformance-blueprint.md#63-budget-reservation).

## Contention proof

Run `php tools/prove-budget.php sqlite` after Composer installation on Linux
with pcntl and PDO SQLite. The PostgreSQL mode uses the local libpq settings
and requires a fresh disposable database named `budget_proof`. It creates
two tables and leaves them for inspection. Use a separate private cluster
per run. The parent closes its connection before forking. Four and sixteen
workers contend on either one identity or distinct identities in one account.
Each request needs 60 of 100 units. The expected outcome is one persisted
reservation and one dispatch permit. No actual request is sent.

An account constraint forces a failure between the reservation and account
writes. The check verifies the transaction rolls back. Independent PDO reads
observe the stored rows. All budget writes run through DatabaseBudgetStore.

## Optional Database adapter

Install kariricode/database ^5.1.1 in the host when using this internal
adapter. The development lock pins v5.1.1 at
`9268d8c9df94ae38905057d5285f7a17c61f1339`. The core has no new mandatory
runtime dependencies. Provision the [schema](../../resources/database/budget.sql)
on a fresh database. The host provisions one account per tenant and supplies
the trusted tenant ID separately for each call. Use a dedicated writer with
native integer fetches and one outermost transaction. An ambient transaction
would permit dispatch before durable commit and is refused.

The first update takes the tenant lock before reading any reservation.
Keep the account currency fixed while obligations exist. The current price
revision controls admission only. The original revision governs settlement.
The entry is authoritative for each charge. The admission counter saturates
at PHP_INT_MAX and blocks further reservations if the sum cannot fit. Never
bill from this counter. Compute billing totals separately with exact arithmetic.
A blocked account can still settle outstanding reservations.

Only Apply on a fresh reservation allows dispatch. Treat a storage failure
as uncertain. Discard the connection and reconcile using the same identity.
No adapter claim covers a remote provider, an external receipt verifier,
the application outbox, account provisioning or row-level security.

For a third race, half the workers confirm a charge and half confirm absence
on the same held reservation. Check one terminal transition, exact replays
from the winning side, conflicts from the losing side and the final balance.
The two synthetic outcomes test serialization, never the authority of a receipt.
