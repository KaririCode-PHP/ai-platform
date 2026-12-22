# KC-AI-005 — Runtime Inspector

Status: proposed normative draft v0.3.0 | Owner: `cli + runtime` | Priority: P1

## Scope and baseline
CLI AST/container/router inspectors; RuntimeDriver. This baseline is structural or documentary evidence, not runtime certification.

## Normative requirements
- **KC-AI-005-R01** MUST expose sanitized read-only snapshots.
- **KC-AI-005-R02** MUST require explicit scope.
- **KC-AI-005-R03** MUST never instantiate arbitrary discovered classes.

## Threat model
Secret disclosure; side effects; cross-tenant inspection. Treat model output and retrieved content as untrusted.

## Acceptance
Snapshot fixtures; secret canaries; isolation tests. Each requirement MUST have a traceable test or explicit independent review record.

## Admission
Apply Specification 4.9.0 and ARFA 1.3 at the claimed conformance level; verify current DevKit gates without weakening them. Test PHP 8.4 and 8.5. Record commit SHA, tool versions, test results, limitations and artifact digests. No release on missing mandatory evidence.

## Verification protocol

| Requirement | Test ID | Acceptance oracle |
|---|---|---|
| KC-AI-005-R01 | KC-AI-005-T01 | Secret canary absent from serialized snapshot |
| KC-AI-005-R02 | KC-AI-005-T02 | Missing scope rejected before inspection |
| KC-AI-005-R03 | KC-AI-005-T03 | Discovery fixture constructor counter remains zero |

All tests MUST run against a pinned candidate revision. Missing evidence is NOT_RUN and blocks admission. Test fixtures MUST be synthetic and contain no production secrets.
