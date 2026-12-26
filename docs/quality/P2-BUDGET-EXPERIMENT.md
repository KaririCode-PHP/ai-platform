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
dependency. The production adapter belongs at the KaririCode Database boundary.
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

A synthetic interrupted insert exercises rollback, followed by reopening,
uncertain usage, settlement above the ceiling, replay and conflicting release.
The PDO code is a bounded test fixture only, with small totals and fixed prices.
It does not implement the production Database adapter or provider accounting.
