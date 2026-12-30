# P3 tool argument buffer development slice

Status: internal development, not a transport, tool executor, or admission.

Requirement mapping: KC-AI-010-R04/R11 and NEG-09 in the conformance
blueprint require bounded assembly and discarded incomplete arguments.
The new internal buffer owns only one proposal, not a provider connection
or a registry of tool calls. Its declaration is host-owned, and the caller
must provide observations from a trusted monotonic clock and terminal
adapter. There is no model-controlled authority.

The buffer counts bytes before appending (including split UTF-8 bytes),
fails closed on expiry, backwards time or overflow, and cannot be reused
after discard or completion. A refusal, incomplete result or explicit
cancellation destroys the logical buffer. This is not secure memory
erasure. Only a completed outcome reaches the existing Serializer strict
reader; malformed UTF-8/JSON, duplicate members and non-object arguments
fail without exposing diagnostics. The parsed object remains untrusted;
tool-specific schema, canonical argument binding, authorization and
execution belong to later integration gates.

| Requirement | Executable development evidence | Remaining evidence |
| --- | --- | --- |
| KC-AI-010-R04/T04 | Exact and exceeded byte budget; elapsed and regressing clock; cancellation | Network limits, real cancellation, multiple concurrent calls |
| KC-AI-010-R11/T11 / NEG-09 | Refusal, incomplete terminal and discard are absorbing; malformed/duplicate arguments never produce an object | Provider correlation, schema and actual dispatch isolation |
| KC-AI-010-R12 / KC-AI-009-R05 | No usage inference in this slice | Complete usage accounting and reconciliation |

Tests: `tests/Unit/Streaming/ToolArgumentBufferTest.php`. The existing
traceability rows remain NOT_RUN for the full end-to-end acceptance oracles.
The buffer is not yet on an admitted provider's request path. Transport
ownership remains Service Client (ADR-002); no HTTP client or alternative
JSON parser is introduced. No new public API or exception code is allocated.

The host-supplied byte ceiling bounds this buffer, not the full PHP process,
total streamed events, token consumption or parser memory. The deadline is
checked at each observation, not an independent timer or a guarantee
against a blocked read. Durable usage and reserved unknown charges must
remain governed by the P2 ledger. All applicable admission gates remain
mandatory.
