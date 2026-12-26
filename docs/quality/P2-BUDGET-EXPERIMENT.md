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
