# KC-AI-010 — AI Platform

Status: proposed normative draft v0.3.0 | Owner: `ai-platform` | Priority: P0

## Scope and baseline
Service Client transport and resilience ports. This baseline is structural or documentary evidence, not runtime certification.

## Normative requirements
- **KC-AI-010-R01** MUST provide chat and embedding ports.
- **KC-AI-010-R02** MUST explicit model capabilities.
- **KC-AI-010-R03** MUST immutable request/result.
- **KC-AI-010-R04** MUST bounded streaming.
- **KC-AI-010-R05** MUST schema validation.
- **KC-AI-010-R06** MUST atomic budget reservation.
- **KC-AI-010-R07** MUST provider-specific adapters.

## Threat model
Unsupported feature; malformed output; partial stream; duplicate charge. Treat model output and retrieved content as untrusted.

## Acceptance
Fake provider suite; two provider adapters; cancellation and budget race tests. Each requirement MUST have a traceable test or explicit independent review record.

## Admission
Apply Specification 4.9.0 and ARFA 1.3 at the claimed conformance level; verify current DevKit gates without weakening them. Test PHP 8.4 and 8.5. Record commit SHA, tool versions, test results, limitations and artifact digests. No release on missing mandatory evidence.

## Verification protocol

| Requirement | Test ID | Acceptance oracle |
|---|---|---|
| KC-AI-010-R01 | KC-AI-010-T01 | Fake chat and embedding implementations pass port tests |
| KC-AI-010-R02 | KC-AI-010-T02 | Unsupported capability fails before outbound request |
| KC-AI-010-R03 | KC-AI-010-T03 | Mutation of input cannot alter stored request |
| KC-AI-010-R04 | KC-AI-010-T04 | Cancellation closes stream; bounded buffer |
| KC-AI-010-R05 | KC-AI-010-T05 | Invalid structured response cannot reach consumer as valid |
| KC-AI-010-R06 | KC-AI-010-T06 | Concurrent reservations never exceed limit |
| KC-AI-010-R07 | KC-AI-010-T07 | Two adapters pass same fixture suite |

All tests MUST run against a pinned candidate revision. Missing evidence is NOT_RUN and blocks admission. Test fixtures MUST be synthetic and contain no production secrets.

## v0.3.0 clarification

- **KC-AI-010-R08** MUST separate four validation gates: transport and
  supported protocol, completion and terminal outcome, strict JSON parsing
  and schema validation, then semantic invariants. Duplicate JSON keys MUST
  be rejected before validation or canonical hashing. No type coercion.
- **KC-AI-010-R09** MUST retain reservations for uncertain external charges
  pending reconciliation. No blind retry after partial output or uncertain
  execution; a timeout does not establish absence of a charge.
- **KC-AI-010-R10** MUST represent monetary accounting in integer micro-units,
  bind a price revision and currency to each reservation, and preserve actual
  provider overruns. A provider overrun MUST block new reservations and
  trigger reconciliation; it is not equivalent to an invalid amount to discard.
- **KC-AI-010-R11** MUST buffer streamed tool arguments within a declared
  size and deadline. Incomplete output, length exhaustion or disconnect
  MUST NOT cause partial tool execution. Even complete tool proposals
  remain untrusted and require separate authorization.
- **KC-AI-010-R12** MUST preserve provider-specific usage semantics in adapters.
  Requesting streaming usage where supported (e.g. provider-specific
  `stream_options.include_usage`) is not a guarantee that final usage arrives.
  Unsupported or absent final usage MUST be represented as unknown.

| Requirement | Test ID | Acceptance oracle |
|---|---|---|
| KC-AI-010-R08 | KC-AI-010-T08 | Coercive, duplicate-key, malformed and semantically invalid inputs are rejected at the appropriate gate |
| KC-AI-010-R09 | KC-AI-010-T09 | Unknown external usage retains the reservation until authorized reconciliation |
| KC-AI-010-R10 | KC-AI-010-T10 | Fractional micro-units are rejected; actual overruns are retained and next admission fails |
| KC-AI-010-R11 | KC-AI-010-T11 | Partial tool calls and exhausted streams cannot reach a tool executor |
| KC-AI-010-R12 | KC-AI-010-T12 | Missing final provider usage produces unknown accounting without guessed token counts |

The wire contract does not establish authorization, enforce atomic budgets or
prove provider receipts. These remain behavioral tests of actual implementation.
