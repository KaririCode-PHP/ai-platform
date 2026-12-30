"""P2 transaction experiment. Synthetic facts only, no production authority."""
from concurrent.futures import ThreadPoolExecutor
from contextlib import closing
from pathlib import Path
import sqlite3
from tempfile import TemporaryDirectory
from threading import Barrier
from unittest import TestCase, main

MAX = 2**63 - 1


def micros(value):
    return type(value) is int and 0 <= value <= MAX


def apply(path, tenant, key, invocation, ceiling, *, currency="USD", price="p1",
          event="reserve", actual=None, barrier=None):
    """Confirmed events stand for independently verified evidence in this test."""
    if not micros(ceiling) or (event == "charged" and not micros(actual)):
        return "invalid"
    if event != "charged" and actual is not None:
        return "invalid"
    with closing(sqlite3.connect(path, timeout=5)) as db, db:
        if barrier is not None:
            barrier.wait(timeout=5)
        # Acquire the write lock before reading either identity or headroom.
        db.execute("BEGIN IMMEDIATE")
        account = db.execute("SELECT cap FROM account WHERE tenant=? AND currency=?",
                             (tenant, currency)).fetchone()
        if account is None or price != "p1":
            return "denied"
        identity = (tenant, key)
        row = db.execute("""SELECT invocation, ceiling, currency, price, state, actual
                            FROM entry WHERE tenant=? AND id=?""", identity).fetchone()
        binding = (invocation, ceiling, currency, price)
        if row and row[:4] != binding:
            return "conflict"
        if event == "reserve":
            if row:
                return "replay"
            spent, held, blocked = totals(db, tenant)
            if blocked or ceiling > account[0] - spent - held:
                return "denied"
            db.execute("INSERT INTO entry VALUES (?,?,?,?,?,?,'reserved',NULL)",
                       identity + binding)
            return "reserved"
        if not row:
            return "denied"
        state = {"unknown": "held_unknown", "no_charge": "released",
                 "charged": "committed"}.get(event)
        if state is None:
            return "denied"
        if row[4:] == (state, actual):
            return "replay"
        if row[4] in ("committed", "released"):
            return "conflict"
        db.execute("UPDATE entry SET state=?, actual=? WHERE tenant=? AND id=?",
                   (state, actual) + identity)
        return state


def totals(db, tenant):
    # Python integers preserve aggregate overruns even beyond SQLite int64.
    spent = held = 0
    blocked = False
    for state, ceiling, actual in db.execute(
            "SELECT state, ceiling, actual FROM entry WHERE tenant=?", (tenant,)):
        if state in ("reserved", "held_unknown"):
            held += ceiling
        if state == "committed":
            spent += actual
            blocked |= actual > ceiling
    return spent, held, blocked


class BudgetTest(TestCase):
    def setUp(self):
        directory = TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.path = Path(directory.name) / "ledger.db"
        with closing(sqlite3.connect(self.path)) as db, db:
            db.executescript("""
                CREATE TABLE account(tenant TEXT PRIMARY KEY, currency TEXT, cap INTEGER);
                CREATE TABLE entry(tenant TEXT, id TEXT, invocation TEXT, ceiling INTEGER,
                    currency TEXT, price TEXT, state TEXT, actual INTEGER,
                    PRIMARY KEY(tenant,id));
            """)
            db.executemany("INSERT INTO account VALUES (?, 'USD', ?)",
                           [("a", 100), ("b", MAX)])

    def snapshot(self, tenant="a"):
        with closing(sqlite3.connect(self.path)) as db:
            return totals(db, tenant)

    def race(self, calls):
        start = Barrier(len(calls))
        with ThreadPoolExecutor(max_workers=len(calls)) as workers:
            jobs = [workers.submit(apply, self.path, *args, barrier=start, **kwargs)
                    for args, kwargs in calls]
            return sorted(job.result() for job in jobs)

    def test_competing_reservations(self):
        self.assertEqual(self.race([(("a", key, key, 60), {}) for key in "xy"]),
                         ["denied", "reserved"])
        self.assertEqual(self.snapshot(), (0, 60, False))
        self.assertEqual(apply(self.path, "a", "z", "z", 40), "reserved")

    def test_duplicate_and_conflicting_identity(self):
        args = ("a", "x", "i", 60)
        self.assertEqual(self.race([(args, {})] * 2), ["replay", "reserved"])
        self.assertEqual(apply(self.path, "a", "x", "j", 60), "conflict")
        self.assertEqual(apply(self.path, "a", "x", "i", 61), "conflict")
        self.assertEqual(apply(self.path, *args, price="p2"), "denied")
        self.assertEqual(apply(self.path, *args, currency="EUR"), "denied")
        self.assertEqual(apply(self.path, "b", "x", "i", 60), "reserved")
        self.assertEqual(self.snapshot(), (0, 60, False))

    def test_abort_and_reconciliation(self):
        args = (self.path, "a", "x", "i", 90)
        self.assertEqual(apply(*args), "reserved")
        self.assertEqual(apply(*args, event="unknown"), "held_unknown")
        self.assertEqual(apply(*args, event="unknown"), "replay")
        self.assertEqual(apply(*args, event="timeout"), "denied")
        self.assertEqual(apply(*args, event="charged"), "invalid")
        self.assertEqual(apply(self.path, "a", "y", "j", 11), "denied")
        self.assertEqual(self.snapshot(), (0, 90, False))
        self.assertEqual(apply(*args, event="no_charge"), "released")
        self.assertEqual(apply(*args), "replay")
        self.assertEqual(apply(*args, event="charged", actual=1), "conflict")
        self.assertEqual(self.snapshot(), (0, 0, False))

    def test_overrun_below_tenant_limit_still_blocks(self):
        args = (self.path, "a", "x", "i", 20)
        self.assertEqual(apply(*args), "reserved")
        self.assertEqual(apply(*args, event="charged", actual=21), "committed")
        self.assertEqual(apply(*args, event="charged", actual=21), "replay")
        self.assertEqual(apply(*args, event="charged", actual=22), "conflict")
        self.assertEqual(self.snapshot(), (21, 0, True))
        self.assertEqual(apply(self.path, "a", "y", "j", 1), "denied")

    def test_competing_settlements(self):
        args = ("a", "x", "i", 50)
        self.assertEqual(apply(self.path, *args), "reserved")
        self.assertEqual(apply(self.path, *args, event="unknown"), "held_unknown")
        results = self.race([(args, {"event": "charged", "actual": 30}),
                             (args, {"event": "no_charge"})])
        self.assertIn(results, [["committed", "conflict"], ["conflict", "released"]])
        self.assertEqual(self.snapshot(), (30 if "committed" in results else 0, 0, False))

    def test_integer_domain_and_overflow(self):
        for invalid in (True, -1, 1.0, 0.01, "1", MAX + 1):
            self.assertEqual(apply(self.path, "b", "x", "i", invalid), "invalid")
        self.assertEqual(apply(self.path, "b", "x", "i", MAX - 1), "reserved")
        self.assertEqual(apply(self.path, "b", "y", "j", 2), "denied")
        self.assertEqual(apply(self.path, "b", "y", "j", 1), "reserved")
        for key, invocation, ceiling in (("x", "i", MAX - 1), ("y", "j", 1)):
            self.assertEqual(apply(self.path, "b", key, invocation, ceiling,
                                   event="charged", actual=MAX), "committed")
        self.assertEqual(self.snapshot("b"), (2 * MAX, 0, True))


if __name__ == "__main__":
    main()
