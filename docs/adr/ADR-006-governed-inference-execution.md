# ADR-006: Settle a governed call by evidence alone

- Status: Proposed. The maintainer confirms it with the first release
- Date: 2026-12-29

## Context

`BoundedChatModel` checks an answer and knows nothing about money. `DatabaseBudgetStore` keeps an account and knows
nothing about models. An application that joins the two by hand can go wrong at every step: it calls without a
reservation, or it frees the ceiling after a timeout.

Three facts make this hard. A call can cost money although it failed on this side. The bill arrives later than the
answer, and from another place. And the process can end at any moment between the two.

A first draft took the cost from the code that made the call and compared it with evidence. When the evidence was
missing, a good answer was thrown away, and the only way to it was a second paid call. Everybody who had the store
could also book "no charge", and a real bill that came later found the reservation closed.

## Decision

1. **One class runs the whole call.** `GovernedInferenceExecutor` holds the model, the budget store and the charge
   authority. `execute()` reserves the ceiling, calls the model, holds the reservation and settles it. Each step in
   the store is one short transaction, and none is open while the model works.
2. **Only evidence settles.** The store asks the `ChargeAuthority` of the application what the call cost. The answer
   is a charge of zero or more, or the statement that nothing was charged. No method of the store takes an amount or
   a release from its caller. Without evidence the whole ceiling stays reserved.
3. **The answer waits for its cost.** While the cost is not confirmed, the application gets a `WithheldAnswer`. It
   shows neither the answer nor a part of it. `settle()` asks the authority again, and gives the answer out as soon
   as the cost is confirmed, also when another process has settled the reservation. The model is not called again.
4. **A charge settles at any time, a release only after the call.** A charge that arrives while the reservation is
   still `reserved` is booked. "Nothing was charged" is refused in that state, because the call may still be running.
5. **An error of the model never leaves `execute()`.** After the call has started, every outcome is a result. An
   exception means one thing only: the reservation failed, and nothing was sent.

| What happened | The account | What `execute()` returns |
|---|---|---|
| The store refuses the reservation, or has it already | unchanged | `NotDispatched` with the decision of the store. No call |
| The store fails at the reservation | perhaps reserved | nothing: it throws `BudgetStorageException`. No call |
| A stored row cannot be right | unchanged | nothing: it throws `CorruptRecordException`. No call |
| The connection of the store is inside a transaction | unchanged | nothing: it throws `OpenTransactionException`. No call |
| An answer, and a confirmed charge | the charge is booked | `Committed` with the answer and the amount |
| No usable answer, and a confirmed charge | the charge is booked | `CommittedRejected` with the failure and the amount |
| The provider charged nothing | the ceiling is free | `Released` with the answer or the failure |
| No evidence, or the authority fails | the ceiling is held | `HeldUnknown` with the withheld answer or the failure |
| `DatabaseChargeAuthority` cannot read a receipt | the ceiling is held | `SettlementUnconfirmed` with the withheld answer or the failure |
| The store fails or refuses after the call | the ceiling stays reserved | `SettlementUnconfirmed` with the withheld answer or the failure |

"No usable answer" is a timeout, a provider that failed, or an answer that did not pass a gate. A model that refuses
or stops early has answered, and that answer waits for its cost like any other.

### Signed charges

`DatabaseChargeAuthority` is an authority for an application whose billing process can tell what one call cost. It
needs `resources/database/charge-receipts.sql`, installed after `budget.sql`, and ext-sodium.

- The billing process finds the provider's record of one attempt, checks that it belongs to the reservation, and
  signs the text that `ChargeReceiptJson::write()` gives with Ed25519.
- The signing key stays in that process. The application configures the public key and the name of the source. No
  request and no answer chooses them. A name of another form, a key of another length and a missing ext-sodium are
  refused when the authority is built, because it could never confirm anything.
- The signed text names its purpose, the source, the reference of the record, the tenant, the reservation, the
  invocation, the attempt, the currency, the price revision, the ceiling, the outcome and the amount. Amounts are
  decimal strings, because many JSON readers round an integer above 2^53.
- `record()` checks the signature and the reservation, and stores the receipt. A reservation takes one receipt, and
  a reference is used once in its source. The same receipt again is a replay. Another one is a conflict, and a
  person has to look at it.
- The signature is checked again at each read, so a changed row confirms nothing. Give only the billing process the
  right to write to this table.
- Keep the name of the source and the old public key while a reservation from their time is open.

The library knows no receipt format of any provider. The billing process of the application translates.

### After a crash

A process can end at any moment, and its reservation then stays `reserved`. The database cannot tell whether the
model was called.

`DatabaseBudgetStore::unresolved()` returns the reservations of a tenant whose cost is still open, `reserved` and
`held_unknown`, the oldest first. Each reservation keeps the time at which it was made, by the clock that the
application gives to the store. A job of the application goes through them:

1. It takes the reservations that are older than the longest call can last. A younger one may belong to a call that
   is running.
2. It settles each of them by evidence. A charge is booked at once.
3. "Nothing was charged" is refused as long as a reservation is `reserved`. For such evidence the job calls `hold()`
   first. It says with it that the call is over, and the library cannot know that.

No step calls the model. The database has a digest of the question and not the question, and the answer of the dead
process is lost. Another call is a new attempt with a reservation of its own, after evidence has ended the old one.

### What proves nothing

A sum for a day or a project, an estimate, a token count, a timeout and a missing line on an invoice prove neither a
charge nor its absence.

### Amendment of 2026-12-29: a provider without a record for each call

Proposed for the maintainer to confirm.

Some providers state a cost for a day or a project, never for one call. What happens then is decided by the authority
of the application, not by the library. It has one rule: the only amount that it may confirm without a record is the
whole ceiling, never less. Less would be an estimate, and it would free money that may be spent. The account then
limits the sum of the ceilings, not the sum of the bills.

## Consequences

- An answer can be ready and out of reach for as long as the bill takes. For a model on your own machine the
  authority confirms a cost of zero at once, and nothing waits.
- A withheld answer lives in the memory of its process. When the process ends, the answer is lost and the reservation
  stays. The library writes no answer to a disk.
- The executor cannot see whether the model was reached. A request that fails before it is sent, for example because
  the schema is deeper than the policy allows, holds its ceiling as well. Try a new configuration with
  `BoundedChatModel` alone.
- A call costs three short transactions.

## Alternatives Considered

- **Give the answer out at once and settle later.** Rejected: an application that has its answer has no reason left
  to settle, and the held ceilings add up until the account refuses everything.
- **Throw the answer away while the cost is unknown.** Rejected: the next step would be a second call for the same
  answer.
- **Let the calling code report the cost.** Rejected: evidence overrules every report, so a wrong report could only
  keep a proven charge out of the account.
- **Let the calling code release a call that it believes was never sent.** Rejected: one wrong belief frees money
  that was spent, and the later bill finds the reservation closed.
- **Store the withheld answer in the database.** Rejected: the library would keep what a person asked and got, and
  nobody would have decided for how long.

## References

- [KC-AI-010](../spec/KC-AI-010.md), R06, R09, R10 and R12.
- [ADR-005](ADR-005-reservation-attempt-cardinality.md): reservations, attempts and replays.
- [How the budget counts](../explanation/accounting.md): the four states of a reservation.
- RFC 8032, Ed25519.
