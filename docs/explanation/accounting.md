# How the budget counts

This page explains the four states of a reservation, the sums behind a refusal, and why a token count never settles
a charge. [KC-AI-010](../spec/KC-AI-010.md) holds the rules, and
[ADR-006](../adr/ADR-006-governed-inference-execution.md) the evidence that settles a call.

## Money

An amount is an integer number of micro-units, one millionth of a currency unit: 5,000 micro-units of USD are half a
cent. A floating-point number cannot hold every such amount exactly, so none is used. A currency is a code of three
capital letters. Whether that currency exists, and what a token costs, is knowledge of the application.

A reservation keeps the price revision under which it was made. When the prices change, a call that is still open is
settled by the prices that it started with.

## The four states

| State | Meaning | Next |
|---|---|---|
| `reserved` | The ceiling is set aside, and the call may be running | `held_unknown`, `committed` |
| `held_unknown` | The call is over or cut off, and nobody has confirmed its cost. The whole ceiling stays set aside | `committed`, `released` |
| `committed` | The confirmed cost is stored, also when it is above the ceiling or zero | none |
| `released` | It is confirmed that the provider charged nothing. The ceiling is free again | none |

A confirmed charge settles a call at any time, also while it seems to be running: the process may have died after the
provider answered. "Nothing was charged" is different. As long as the call may be running, it can still cost money, so
the ceiling is only freed after the reservation was held.

A new reservation fits when this holds inside one transaction, with the account locked:

`spent + reserved + requested <= limit`

`reserved` counts the ceilings of the first two states. The sum is never formed: the code subtracts from the limit,
so a large amount cannot wrap around.

## Above the ceiling

A provider can charge more than the ceiling, because the ceiling is an estimate of the application. The charge is
stored as it is, and the account is blocked: it takes no new reservation until a person has looked at it and
[opened it again](../how-to/run-the-budget.md#open-and-change-an-account). The calls that are already open can still be
settled.

The column `admission_spent` only decides about new reservations. If the sum of all charges does not fit into an
integer of PHP, the column stays at the largest one and the account is blocked. An invoice is the sum of the single
charges, never this column.

## Tokens are not a bill

A provider reports how many tokens a call used. A `ChatResult` passes that on in `$inputTokens` and `$outputTokens`.
It is information, and nothing is settled with it, for three reasons: a price can depend on more than the count, a
report can be missing when an answer is cut off, and the report comes from the same side that sends the bill. A cost
that somebody computed from tokens is an estimate. If no count was reported, it is null. It is not zero.

## Records for other systems

[`schemas/budget.json`](../../schemas/budget.json) and [`schemas/usage.json`](../../schemas/usage.json) are drafts of
JSON records for a system that wants to exchange budgets and usage. The library does not read or write them, and they
are not the tables of [`resources/database/`](../../resources/database).
