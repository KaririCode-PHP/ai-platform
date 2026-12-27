# Accounting and streaming invariants

Status: proposed v0.3.0 contract. Provider-neutral core; model-specific
transport, storage, pricing and observability belong in adapters.

## Budget records

The budget record identifies a tenant and invocation and has its own unique
reservation identifier. Currency is an ISO 4217 alphabetic identifier; its
actual membership and price revision availability are semantic checks.
All monetary values use integer micro-units (one millionth of a currency
unit), never binary floating-point currency. JSON integers are wire values;
production parsers also enforce PHP integer bounds and reject numeric strings.
A price revision is frozen with each reservation. The reservation ceiling is
distinct from the ledger's aggregate reserved, spent and limit amounts.

In a single atomic transaction, a new reservation MUST satisfy:

`spent_micros + reserved_micros + requested_micros <= limit_micros`

Use overflow-safe arithmetic. Duplicate reservation IDs in the same tenant are
idempotent only for the exact same invocation, amount, currency and revision;
conflicting reuse fails. The ledger snapshot fields in the wire record describe
post-operation aggregate state, not separate charges. They are not sufficient
to prove atomicity.

| Status | Committed amount | Reconciliation |
|---|---|---|
| reserved | null | false |
| held_unknown | null | true |
| committed | actual nonnegative amount | true if overrun or otherwise unresolved |
| released | null | false |

Transitions from reserved to held_unknown MUST retain the reservation ceiling
against the ledger. Releasing a reservation requires confirmed absence of a
charge or an authorized reconciliation decision. A provider-reported overrun
is recorded as the actual amount without clipping it to the reservation
ceiling. Block new reservations and reconcile if the ledger exceeds its
limit. A schema cannot compare sibling values or enforce temporal transitions;
the semantic gate MUST do so.

## Usage records

Usage accounting status describes the certainty of input/output token counts.
Authoritative counts require complete counts and a provider report. Partial or
unavailable data must not be filled with zero. A real reported zero is valid.
Cost provenance is a separate dimension: estimated, provider-reported,
billed, or unknown. A calculated estimate based on authoritative token counts
is still an estimate, not billed cost. A billing report may establish cost
without establishing all token counts.

The model identifier, immutable model/price revision, tenant, invocation,
provider, currency and capture time provide traceable attribution. Provider
overrun of a requested output ceiling is recorded as observed; it triggers
reconciliation rather than being silently truncated. A declared capability
must be enforced before sending a request.

The v0.3.0 records extend the v0.2.0 draft: renamed monetary fields explicitly
include the micro-unit suffix; old wire formats are not silently accepted.
The supplied v0.3.0 generator used floating-point currency and truncated
hash examples; that approach is not compatible with the v0.2.0 accounting
invariant. This draft retains integer micro-units. A future stable migration
must be versioned; neither baseline is a published runtime API.

## Stream terminal handling

1. Verify transport, timeout, provider and supported protocol.
2. Verify the terminal state and provider-specific completion semantics.
3. Parse complete JSON without duplicate keys or coercion; validate its schema.
4. Validate business, identity, budget and correlation invariants.

The consumer MUST enforce byte, token, time and concurrency budgets; output
cannot remain unbounded. Reject malformed or incomplete structured responses.
Assemble tool argument fragments only within bounded adapter buffers. If a
stream aborts or finishes due to an output length ceiling, discard incomplete
tool proposals. Complete model-generated proposals are still untrusted and
cannot confer permission to execute a tool.

A stream aborted without a final authoritative usage block is explicitly
unknown. Keep the reservation while any charge is uncertain; never
automatically retry uncertain external work. Recovery requires the
reconciliation mechanism owned by the orchestration boundary and evidence
appropriate to the provider. No claim of exactly-once execution across
an external system is implied.

The internal Chat Completions and Anthropic Messages text adapters reject
finalization after cancellation, an exhausted deadline, a regressed
monotonic observation or a repeated finalization. Rejection permanently
invalidates the original usage collector, even if it had observed a terminal
report. The host must retain an uncertain charge for reconciliation. The
shared `TextStreamFinalizationTest` covers these five refusal cases and
valid zero-token reports for both adapters (KC-AI-010-R04/R09/R12).
This fixture does not establish live provider or transport admission.

## Verification boundary

Schema fixture tests show wire shape and local cross-field predicates only.
Real provider integration, malformed/duplicate stream sequences, cancellation
race, transactional reservations, tenant isolation, telemetry redaction,
and overrun reconciliation require behavioral tests and independently
traceable evidence. Those gates remain NOT_RUN until implementation exists.
