# KC-AI-009 — AI Observability

Status: proposed normative draft v0.3.0 | Owner: `observability + ai-platform` | Priority: P1

This draft is not part of `kariricode/ai-platform` 0.1.0. The library tells a listener how each governed call ended
(KC-AI-010-R14) and writes no telemetry of its own ([ADR-007](../adr/ADR-007-scope-of-the-first-release.md)). The draft
stays here until an owner takes it up.

## Scope and baseline
Existing traces, metrics, logs and redaction. This baseline is structural or documentary evidence, not runtime certification.

## Normative requirements
- **KC-AI-009-R01** MUST record model, operation, usage, latency and cost provenance.
- **KC-AI-009-R02** MUST exclude prompts by default.
- **KC-AI-009-R03** MUST bound cardinality.
- **KC-AI-009-R04** MUST distinguish estimated and billed usage.

## Threat model
PII leakage; unbounded labels; incorrect cost. Treat model output and retrieved content as untrusted.

## Acceptance
Redaction canaries; usage reconciliation; bounded label tests. Each requirement MUST have a traceable test or explicit independent review record.

## Admission
Apply Specification 4.9.0 and ARFA 1.3 at the claimed conformance level; verify current DevKit gates without weakening them. Test PHP 8.4 and 8.5. Record commit SHA, tool versions, test results, limitations and artifact digests. No release on missing mandatory evidence.

## Verification protocol

| Requirement | Test ID | Acceptance oracle |
|---|---|---|
| KC-AI-009-R01 | KC-AI-009-T01 | Every inference emits operation and usage status |
| KC-AI-009-R02 | KC-AI-009-T02 | Prompt and credential canaries absent by default |
| KC-AI-009-R03 | KC-AI-009-T03 | 10k distinct request IDs do not become metric labels |
| KC-AI-009-R04 | KC-AI-009-T04 | Estimated usage never labelled billed |

All tests MUST run against a pinned candidate revision. Missing evidence is NOT_RUN and blocks admission. Test fixtures MUST be synthetic and contain no production secrets.

## v0.3.0 clarification

- **KC-AI-009-R05** MUST record authoritative, estimated and unknown usage
  separately. An interrupted stream without complete authoritative usage
  MUST NOT be reported as zero consumption. Preserve price revision and the
  distinction between provider-reported usage and billing confirmation.
- Traces and metrics may reference correlation IDs but MUST NOT use unique
  invocation IDs or unbounded values as metric labels. Prompts, model
  responses, tool arguments, credentials and sensitive retrieved text are
  excluded from default telemetry.
- Instrumentation MUST preserve the authenticated tenant boundary and
  integrate with the existing KaririCode Observability component through its
  supported contracts. No independent telemetry backend is mandated.

| Requirement | Test ID | Acceptance oracle |
|---|---|---|
| KC-AI-009-R05 | KC-AI-009-T05 | Aborted or incomplete streams preserve unknown accounting and never synthesize zero usage |
