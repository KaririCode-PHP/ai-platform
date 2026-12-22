# Candidate capability boundaries

These are design sketches consolidated from the v0.2 and v0.3 reference PHP
ports. They are NOT PHP API declarations, do not define Composer dependencies,
and must not be copied into runtime implementations. Each eventual interface
requires a demonstrated consumer and a review of existing Contract APIs.

| Proposed capability | Responsibilities |
| --- | --- |
| ChatModel | Complete immutable, capability-checked request; return typed result and accounting |
| EmbeddingModel | Embed with explicit model revision and vector dimension |
| StreamingModel / Cancellation | Bounded typed events; distinct local vs remote completion |
| BudgetLedger | Atomic reserve, commit actual usage, hold unknown, release only after evidence |
| CapabilityGate | Authorize bound actor/tenant/action/resource/argument digest and expiry |
| ToolExecutor | Execute only a validated, reauthorized invocation; never raw model output |
| Reconciliation | Resolve or escalate unknown outcomes with evidence and stable idempotency |
| Retriever | Fetch only authorized, tenant-scoped, revision-bound content |
| Evidence | Record provenance; verification requires an independent trusted source |

Invocation context, request, result, usage outcome, embedding result and stream
event are candidates for immutable typed values, not generic arrays in the
public domain API. Wire schemas are adapter representations; no serialization
methods on domain objects. Prefer typed value objects and closed enums to
primitive obsession. Expected denials/validation outcomes are domain Results;
exceptional failures use the families defined in official KaririCode Contract.

The v0.3 reference's `float` money, truncated sample SHA-256 values,
and mutable arrays behind readonly wrappers are not endorsed. The separately
owned schema/fixture revisions are the authoritative draft wire representation.
