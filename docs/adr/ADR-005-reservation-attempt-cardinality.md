# ADR-005: Keep one attempt of an invocation open at a time

- Status: Proposed. The maintainer confirms it with the first release
- Date: 2026-12-29

## Context

An invocation is one question to a model. It can need more than one try: the provider was down, or the answer was
cut off. Each try can cost money, so each one has a reservation of its own.

When a call ends without a clear outcome, nobody knows yet whether the provider charged for it. If a second try
starts at that moment, the question may be paid twice. This happens easily. A queue that delivers one message to two
workers is enough, because each worker invents its own attempt id. A first draft of the store refused only the same
attempt id twice. In 50 rounds with two workers it let 100 calls through.

## Decision

1. **An invocation has many attempts, one after the other.** A reservation names a tenant, a reservation id, an
   invocation and an attempt. Inside a tenant the reservation id is unique, and so is the pair of invocation and
   attempt.
2. **Only one attempt is open.** An attempt is open while its row is `reserved` or `held_unknown`. As long as there is
   one, the store answers every other attempt of that invocation with `Conflict`, and no call is made. When evidence
   has committed or released the open attempt, the next one is admitted like any new reservation.
3. **The store decides this in the transaction that reserves.** It locks the row of the account first, so two
   processes cannot both find the invocation free. The application needs no lock of its own.
4. **The same reservation again is a replay, for the same request.** The answer is `Replay`, and no call is made. With
   another request it is a `Conflict`. Otherwise a caller who mixes up two questions would believe that the second
   one was asked.
5. **An invocation can have a limit of its own.** A row in `kc_ai_invocation_budget` limits what all attempts of one
   invocation cost together: the confirmed charges of the earlier ones plus the ceiling of the next. Without such a
   row, only the limit of the account counts.
6. **There is one schema file for every engine,** `resources/database/budget.sql`, and no migration, because no
   earlier schema was released.

### The digest of a request

The row of a reservation keeps a digest of its request. The executor computes it from the same object that it gives
to the model, so nobody can forget it or pass another one. It is the SHA-256 of canonical JSON (RFC 8785) with five
members:

- `purpose` is `kariricode.ai.request.v1`;
- `capability`, `prompt` and `system` are the ones of the request. `system` is an empty text when there is none;
- `schema` is an object with the names of the fields. A text is `["string", minimum length, maximum length]`, an
  integer is `["integer", minimum, maximum]`, and a nested object is an object again. The numbers are decimal
  strings, because canonical JSON has no exact large integers.

The database holds no prompt. A digest is not a secret, though: whoever can read it and knows the schema can test a
guess about a short prompt.

## Consequences

- A question whose cost stays unknown cannot be asked again as the same invocation before somebody settles it.
  [ADR-006](ADR-006-governed-inference-execution.md) says how. An application that cannot wait starts another
  invocation, and it accepts that it may pay twice. The library does not make that choice silently.
- Different invocations of one tenant run at the same time. Only the limit of the account holds them back.
- All reservations of a tenant pass through the lock of one row. The lock lasts for one short transaction and never
  for the call to the model.

## Alternatives Considered

- **Several open attempts with a limit on their sum.** Rejected: that limits the amount, not the second charge, and
  an invocation without a limit row has no limit at all.
- **A unique index over the open attempts.** Rejected: MySQL 8.4 and MariaDB 10.11 and 11.4 refuse an index with a
  condition (tried on 2026-12-29), so it would need a computed column on every engine. The lock on the account
  already decides the question, and it gives an answer instead of a database error.
- **An attempt counts as over after some time.** Rejected: time says nothing about a charge.
- **One row for each invocation, overwritten by each attempt.** Rejected: the charges of the earlier attempts would
  be gone.
- **Let the application pass the digest.** Rejected: it could pass the digest of another request, or forget it, and
  the check would say nothing.
- **Store the prompt instead of a digest.** Rejected: the library would keep what a person asked.

## References

- [KC-AI-010](../spec/KC-AI-010.md), R06, R09 and R10.
- [How the budget counts](../explanation/accounting.md).
- RFC 8785, JSON Canonicalization Scheme.
- `tools/prove-budget.php` lets 4 and then 16 processes ask for an attempt of the same invocation on each engine.
