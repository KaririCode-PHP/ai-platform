# KC-AI-010: AI Platform

This is the specification of `kariricode/ai-platform`. The library asks a language model for a structured answer and
checks the answer before the application uses it. It reserves the cost of the call before the call leaves, and
settles it by evidence afterwards. The text belongs to version 0.1.0. MUST and MUST NOT are read as in BCP 14.

## Scope of 0.1.0

0.1.0 holds the chat port with its four gates, one provider for the Chat Completions format, the governed execution,
the budget store and the signed charges.

Four things are outside of it, and [ADR-007](../adr/ADR-007-scope-of-the-first-release.md) gives the reasons:

| Outside of 0.1.0 | What that means for an application |
|---|---|
| Embeddings | There is no port for vectors. An application that needs them calls its provider itself |
| Streaming | An answer arrives whole or not at all |
| Tool calls through the provider's protocol | A model proposes a tool call as a structured answer. `kariricode/ai-agent` authorizes it and `kariricode/mcp` runs it |
| Telemetry of its own | The library writes no trace, metric or log. It tells the application how each governed call ended (R14), and the application writes it down. [KC-AI-009](KC-AI-009.md) is the draft for more |

## Trust

The application is trusted: its schema, its semantic rule, its provider configuration, its tenant, its prices and its
charge authority. The text that comes back from a model is not trusted, whoever runs the model. A model answer never
grants a permission, names a tenant or proves a cost.

The ceiling of a call is the application's own estimate. It covers everything that the provider may bill for that
call (input, output, cached and reasoning tokens) at the price of the reservation. Without such an upper bound the
application does not make the call.

## Names

The four AI libraries write these names in one form, so that an idempotency key can travel from an agent to a tool.

| Name | Form |
|---|---|
| Reservation id, which is an idempotency key | 16 to 255 characters of `A-Z a-z 0-9 . _ ~ -` |
| Tenant, invocation, attempt, price revision | 1 to 128 characters of UTF-8 text without a control character |
| Currency | 3 capital letters |

Two names are equal when every byte is equal. A database that compares text in another way, as MySQL and MariaDB do
under most collations, MUST NOT mix up two tenants or lead to a second call. It may refuse the second name.

## Requirements

- **KC-AI-010-R01** MUST provide a chat port that takes one prompt, one answer schema and, if there is one, the system
  text of the application, and returns a typed result.
- **KC-AI-010-R02** MUST have a provider state its capabilities, and MUST refuse a request that needs another one
  before anything leaves the process.
- **KC-AI-010-R03** MUST keep a request and a result immutable. A request that no provider could answer MUST be
  refused when it is made, before anything is reserved: one whose prompt or system text is not UTF-8, or whose schema
  is deeper than an answer may be.
- **KC-AI-010-R05** MUST check an answer against the closed schema of its request. An answer that does not fit
  MUST NOT reach the application as a value.
- **KC-AI-010-R06** MUST reserve the ceiling of a call in one atomic step. Spent, reserved and requested amounts
  together never exceed the limit of the account, whatever runs at the same time.
- **KC-AI-010-R07** MUST reach remote and local models through one provider for the Chat Completions format, tested
  with one suite of fixtures. There is no code for a single vendor. One call MUST be one request, with a limit on the
  output and a timeout. A redirect MUST NOT be followed. A response MUST NOT be used when it is not whole, when it
  holds more than one answer, when it does not say how the answer ended, or when it took more than one request.
  [ADR-008](../adr/ADR-008-one-bounded-request-per-call.md) names what the application gets instead.
- **KC-AI-010-R08** MUST pass an answer through four gates in this order: the identity and the size of the response;
  the outcome that the provider states; strict JSON and the schema; the semantic rule of the application. Duplicate
  names MUST be refused before the schema is checked. No type is converted.
- **KC-AI-010-R09** MUST keep the whole ceiling reserved while the cost of a call is unknown. A timeout, an error or
  an interrupted answer proves no absence of a charge. Only evidence from the charge authority of the application
  settles a call. Until then its answer MUST be withheld, and MUST NOT be thrown away. An uncertain call MUST NOT be
  repeated blindly: a new attempt of the same invocation waits until evidence has ended the one before. It is then a
  call of its own, with its own authorization and its own reservation, and the application states that it may be
  repeated. The reservation of a process that died MUST be findable, and evidence MUST settle it without another call.
- **KC-AI-010-R10** MUST count money in integer micro-units, and MUST bind a price revision, a currency and the
  request itself to each reservation. The same reservation with another request MUST be refused, and no call is made.
  A name of another form than the one [above](#names), and an amount that is not an integer from zero up, MUST be
  refused when it is given, by a failure that says which one it is. A charge above the ceiling is stored as it is,
  blocks new reservations of the account and waits for a person. It is not cut and not discarded.
- **KC-AI-010-R12** MUST pass on the token counts that a provider reports, and MUST say "unknown" when it reports
  none. A count is information. It never settles a charge.
- **KC-AI-010-R13** MUST keep the key of a provider and the texts of a request out of every exception and log, and the
  key out of every dump. A dump of a `ChatRequest` shows its texts. A key that would go over plain HTTP to another
  computer MUST be refused.
- **KC-AI-010-R14** MUST tell a listener of the application how each governed call ended: its reservation, its status,
  its cost once it is confirmed, and its time, and no text. A listener that fails MUST NOT change the result.

R04 (bounded streaming) and R11 (tool arguments from a stream) belong to a later version. Their numbers are not used
for anything else.

## Acceptance

Each row is one acceptance criterion. [tests/traceability.csv](../../tests/traceability.csv) names the test that
proves it, and a conformance test holds that every requirement has a row and that every named test exists. The
fixtures are invented: they hold no text of a person, a customer or a provider.

| Requirement | Test ID | What the test shows |
|---|---|---|
| KC-AI-010-R01 | KC-AI-010-T01 | A provider double behind the port gives a typed result |
| KC-AI-010-R02 | KC-AI-010-T02 | A capability that the provider does not state is refused, and the provider is not called |
| KC-AI-010-R03 | KC-AI-010-T03 | A change to the values that built a request or a result does not change it |
| KC-AI-010-R03 | KC-AI-010-T16 | A text that is not UTF-8 and a schema that no answer could fill are refused when the request is made |
| KC-AI-010-R05 | KC-AI-010-T05 | An answer that does not fit the schema never becomes a value |
| KC-AI-010-R06 | KC-AI-010-T06 | Reservations never exceed the limit of the account |
| KC-AI-010-R07 | KC-AI-010-T07 | One provider passes one suite of fixtures for a remote and for a local endpoint |
| KC-AI-010-R07 | KC-AI-010-T19 | Every way in which a call can end costs one request, and each failure has a name of its own |
| KC-AI-010-R08 | KC-AI-010-T08 | Coerced, duplicate, malformed and semantically wrong answers stop at their own gate |
| KC-AI-010-R09 | KC-AI-010-T09 | An unknown cost keeps the reservation until evidence arrives |
| KC-AI-010-R09 | KC-AI-010-T13 | A second attempt of an invocation is refused while the first one is open, also when many processes ask at once |
| KC-AI-010-R09 | KC-AI-010-T14 | An answer whose cost is not confirmed is withheld, and comes out with the evidence, without a second call |
| KC-AI-010-R09 | KC-AI-010-T18 | The reservation of a process that died is found and settled, and the model is not called again |
| KC-AI-010-R10 | KC-AI-010-T10 | A fraction of a micro-unit is refused; a charge above the ceiling is kept and blocks the next reservation |
| KC-AI-010-R10 | KC-AI-010-T15 | A reservation that comes again with another request is a conflict, and no model is called |
| KC-AI-010-R10 | KC-AI-010-T17 | A name of another form makes no reservation, and the failure says which name it is |
| KC-AI-010-R12 | KC-AI-010-T12 | A response without usage gives no token count, and no guess |
| KC-AI-010-R13 | KC-AI-010-T20 | Neither the key nor the prompt is in an exception or its trace, the key is in no dump, and no key goes over plain HTTP to another computer |
| KC-AI-010-R14 | KC-AI-010-T21 | A listener hears of each call once, with its cost and its time and without a text, and changes nothing when it fails |

`tests/fixtures/` holds the answers that these tests share, each with the gate at which it stops. A JSON Schema
validator written by somebody else, in Python, gives the same verdicts.

## ARFA 1.3

This is what the library does for each principle at level 1. The level itself is declared in `composer.json`, when the
maintainer decides it.

| Principle | Where it is |
|---|---|
| P1, immutable state | Every value, result and event is `final readonly`. A change of an account is a transaction in the database |
| P2, a pipeline that runs in one request | An answer passes four gates in a fixed order, and each gate sees only what the one before let through |
| P3, rules that follow the numbers | Each call is admitted or refused by what is spent and reserved at that moment |
| P4, independence of protocols | `ChatProvider`, `BudgetStore` and `ChargeAuthority` are interfaces. HTTP and SQL are only in `src/Integration` |
| P5, observability of each request | The event of R14, with names that lead to the trace of the application. Each failure has a code. A client with the interceptors of `kariricode/service-client` logs and traces the request itself |
