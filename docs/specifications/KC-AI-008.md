# KC-AI-008 — Agent Authorization

Status: proposed normative draft v0.3.0 | Owner: `authorization + contract` | Priority: P0

## Scope and baseline
Authorizer, Policy, Identity, ContextStorage. This baseline is structural or documentary evidence, not runtime certification.

## Normative requirements
- **KC-AI-008-R01** MUST bind actor, tenant, tool, resource, action and expiry.
- **KC-AI-008-R02** MUST deny missing context.
- **KC-AI-008-R03** MUST reauthorize at execution.
- **KC-AI-008-R04** MUST bind approval to canonical argument digest.

## Threat model
Privilege escalation; stale approval; cross-tenant access. Treat model output and retrieved content as untrusted.

## Acceptance
Policy matrix; expired approval; argument substitution rejection. Each requirement MUST have a traceable test or explicit independent review record.

## Admission
Apply Specification 4.9.0 and ARFA 1.3 at the claimed conformance level; verify current DevKit gates without weakening them. Test PHP 8.4 and 8.5. Record commit SHA, tool versions, test results, limitations and artifact digests. No release on missing mandatory evidence.

## Verification protocol

| Requirement | Test ID | Acceptance oracle |
|---|---|---|
| KC-AI-008-R01 | KC-AI-008-T01 | Missing or mismatched binding denies execution |
| KC-AI-008-R02 | KC-AI-008-T02 | Null identity or tenant denied |
| KC-AI-008-R03 | KC-AI-008-T03 | Revocation between approval and execution denies |
| KC-AI-008-R04 | KC-AI-008-T04 | Changed argument digest invalidates approval |

All tests MUST run against a pinned candidate revision. Missing evidence is NOT_RUN and blocks admission. Test fixtures MUST be synthetic and contain no production secrets.
