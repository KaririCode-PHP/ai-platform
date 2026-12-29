# ADR-004: Admit a bounded, synthetic chat slice before provider integration

- Status: Accepted by the maintainer on 2026-12-24 (America/Recife)
- Date: 2026-12-25

## Context

KC-AI-010-R01, R02, R03, R05 and R08 define the first chat slice. A malformed
model answer must not become a typed result. No consumer has yet demonstrated
the first chat port. The existing Examples books lab already demonstrates an
independently authorized effect over HTTP and MCP; it must not gain an implicit
model call or a second implementation of its authority boundary.

Serializer 3.3.0 rejects duplicate decoded member names and preserves the
distinction between integer, float, string, object and list. It deliberately
rounds fractions to their nearest binary double. Thus a consumer cannot infer
that a float with an integral value was originally an integer. The draft
fixture oracle is more general than this runtime numeric representation.

## Decision

1. Use a separate `examples/labs/model-response-validation` consumer, using
   a deterministic, in-process fake provider and a synthetic book
   classification response. No network, real credential, tool execution,
   database mutation or model-generated authority. Do not change the existing
   books lab or examples 04 and 05. The lab is accepted as the first consumer, not yet implemented.
2. Admit only synchronous, structured chat with an explicit immutable request,
   an explicit capability set and a typed result. Capabilities are checked
   before dispatch. An unsupported feature produces a Result, not an exception.
   A malformed dependency response is a Runtime-family fault. A refusal or
   incomplete completion cannot carry a successful structured result.
3. Use the concrete Serializer reader specified by ADR-002 before validating
   a closed, local schema. Reject numeric strings, booleans and floating-point
   values for native integer fields, even if a JSON Schema validator regards
   an exactly integral decimal or exponent as an integer. Do not cast parsed
   floats to integers or rely on canonicalization to recover a discarded
   lexeme. Publish the lexical restriction beside the schema.
4. Use the smallest closed schema vocabulary needed by the consumer:
   object with required known fields, bounded strings and native integers.
   Reuse the shared reader and the official Contract types where their
   semantics suffice. Do not copy MCP's schema compiler or create a general
   JSON Schema interpreter. A structured-response decoder needs an explicit
   acceptance contract and an independent differential oracle for the subset;
   an unsupported schema stops admission, not merely validation of a response.
5. Check transport identity/revision, byte and depth limits, terminal outcome,
   strict parsing and schema, then semantic invariants, in that order.
   Record the first failing gate without logging the response, prompt or secret.
   No live provider adapter can enter P1; the budget ledger, cancellation and
   streaming remain P2/P3, and provider network transport remains P4.
   No assertion of security, performance, ARFA or ASVS admission is implicit.

## Consequences

- Production integer semantics are a documented strict subset of Draft
  2020-12 numeric equality; the differential oracle must test the intersection
  of schema validity and the lexical/native type rules, not pretend that they
  are identical by definition.
- A model result cannot authorize an effect. The existing MCP tool boundary
  retains independent authorization. P1 cannot be used for paid provider
  traffic until the accounting and transport requirements have their evidence.
- If the consumer requires a schema outside this deliberately closed subset,
  the owner of that mechanism must be decided independently before extending
  the runtime; no parallel generic validator is introduced.
- The maintainer explicitly accepted this decision and the named synthetic
  consumer on 2026-12-24, with no production provider or effects. The package entry gate
  and the six production-readiness gates remain distinct.

## Alternatives Considered

- **A live provider first.** Rejected: neither budget reservation nor
  reconciliation and streaming admission has evidence yet.
- **Accept an arbitrary JSON Schema or a caller-supplied permissive validator.**
  Rejected: the contract could then label malformed or unsupported output
  successful; no existing Contract promises closed schema equivalence.
- **Depend on MCP's ToolType or copy Shape.** Rejected: these are tool-specific
  runtime types, and AI Platform owns model inference, not tool transport.
- **Cast a decoded number when it looks integral.** Rejected: rounding can
  transform a fractional wire value into the same float as a genuine integer.
- **Use only a schema fixture as runtime acceptance.** Rejected: the four gates
  and absence of dispatch on unsupported capabilities require behavioral tests.

## References

- [KC-AI-010](../spec/KC-AI-010.md), R01, R02, R03, R05, R08; [accounting and streaming](https://github.com/KaririCode-PHP/ai-platform/blob/a228d911f50c4d32d601aa338b13582185539b58/docs/accounting-and-streaming.md).
- [ADR-002](ADR-002-shared-mechanism-owners.md), [ADR-003](ADR-003-admission-baseline.md).
- [P1 entry gate and measured reuse review](https://github.com/KaririCode-PHP/ai-platform/blob/a228d911f50c4d32d601aa338b13582185539b58/docs/quality/P1-ENTRY-GATE.md).
- [Serializer 3.3.0 StrictJsonReader](https://github.com/KaririCode-PHP/serializer/blob/0e0b60c4c934fe565af17bbe3b0ccec122b3ac6b/src/Core/StrictJsonReader.php).
- [MCP ADR-004](https://github.com/KaririCode-PHP/mcp/blob/34290d9101a16ad9e61cd44c7bcb24662feb2185/docs/adr/ADR-004-closed-tool-schemas.md).
