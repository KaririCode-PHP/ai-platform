# KC-AI-014 — Agentic Security Assurance

Status: proposed normative draft v0.3.0 | Owner: `devkit + authorization` | Priority: P0

## Scope and baseline
SecurityEvidence, ExecutableAdmission, ReleaseAdmission. This baseline is structural or documentary evidence, not runtime certification.

## Normative requirements
- **KC-AI-014-R01** MUST bind evidence to commit, tool version, scope and artifact digest.
- **KC-AI-014-R02** MUST require independent verification.
- **KC-AI-014-R03** MUST block admission when evidence is missing.
- **KC-AI-014-R04** MUST distinguish assumptions from verified claims.

## Threat model
Forged evidence; stale SHA; circular trust; skipped gate. Treat model output and retrieved content as untrusted.

## Acceptance
Tamper and replay rejection; independent verifier; mandatory gate failure. Each requirement MUST have a traceable test or explicit independent review record.

## Admission
Apply Specification 4.9.0 and ARFA 1.3 at the claimed conformance level; verify current DevKit gates without weakening them. Test PHP 8.4 and 8.5. Record commit SHA, tool versions, test results, limitations and artifact digests. No release on missing mandatory evidence.

## Verification protocol

| Requirement | Test ID | Acceptance oracle |
|---|---|---|
| KC-AI-014-R01 | KC-AI-014-T01 | Changed artifact bytes fail verification |
| KC-AI-014-R02 | KC-AI-014-T02 | Producer cannot self-approve mandatory independent gate |
| KC-AI-014-R03 | KC-AI-014-T03 | Missing required gate blocks admission |
| KC-AI-014-R04 | KC-AI-014-T04 | Assumption cannot be promoted without independent evidence |

All tests MUST run against a pinned candidate revision. Missing evidence is NOT_RUN and blocks admission. Test fixtures MUST be synthetic and contain no production secrets.
