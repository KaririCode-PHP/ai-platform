# P1 structured-response schema gate

Scope: the schema portion of gate three, ADR-004 and KC-AI-010-R05/R08.
The base is the merged entry record, not release admission. This record describes the isolated gate. The surrounding
[P1 chat pipeline](P1-CHAT-PIPELINE.md) is under development; no response can
trigger tool execution.

The closed vocabulary accepts a nested object with required known field names
(nonempty UTF-8 strings, excluding integer PHP array keys), inclusive
Unicode code-point string bounds, and inclusive PHP native integer bounds.
Arbitrary validators, unknown properties, arrays in place of objects, and
number or Boolean coercion are refused. An invalid definition is a
Configuration-family failure AIP_5701; an invalid dependency response is a
Runtime-family failure AIP_5700, with no raw input or chained parser error.
The concrete Serializer reader is reused rather than copied.

The decoder is internal: the surrounding pipeline must enforce transport
identity/revision, byte and depth limits and terminal completion before
invocation, and semantic invariants after it. Decoded shapes contain only
immutable JSON objects and native strings/integers.

## Independent comparison

The synthetic book classification fixture has a nested category and confidence.
The pinned Draft 2020-12 validator plus a native integer lexical restriction
checks the expected cases with Python's exact Decimal parsing and duplicate
key detection. The PHP test compares the same case IDs at the schema gate;
semantic rejection is deliberately not performed by this gate.

- `tools/verify-p1-fixtures.py`: independent fixture oracle.
- `tests/Unit/Schema/StructuredResponseDecoderTest.php`: test-first comparison,
  malformed/duplicate names, native types, depth, fixed failure message.
- `tests/Unit/Schema/SchemaDefinitionTest.php`: invalid definitions, singleton
  bounds, Unicode and array alias isolation, registered exception codes.

The first test run before implementation failed on all 30 vectors because
the schema types were not available. Local evidence is collected separately
against the actual candidate. An isolated schema gate PASS is not a full
P1-C04 through C08 verdict.

## Remaining gates

The local pipeline now covers capability and immutable request, terminal and
transport checks, typed chat result and a synthetic semantic decision. Remaining:
expanded differential cases,
model-output containment, named Examples consumer, applicable performance
lanes and owner-controlled scan policy. ARFA and ASVS remain undeclared.
The existing traceability ledger retains NOT_RUN for the full requirements.
