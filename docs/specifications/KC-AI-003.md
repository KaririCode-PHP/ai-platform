# KC-AI-003 — Engineering Knowledge API

Status: proposed normative draft v0.3.0 | Owner: `devkit + documentation` | Priority: P0

## Scope and baseline
Knowledge export, federation and integrity classes. This baseline is structural or documentary evidence, not runtime certification.

## Normative requirements
- **KC-AI-003-R01** MUST return source URI, revision, digest and scope.
- **KC-AI-003-R02** MUST distinguish missing evidence from negative evidence.
- **KC-AI-003-R03** MUST reject untrusted sources.

## Threat model
Stale index; poisoned document; missing provenance. Treat model output and retrieved content as untrusted.

## Acceptance
Pinned revision lookup; tamper rejection; offline fixture. Each requirement MUST have a traceable test or explicit independent review record.

## Admission
Apply Specification 4.9.0 and ARFA 1.3 at the claimed conformance level; verify current DevKit gates without weakening them. Test PHP 8.4 and 8.5. Record commit SHA, tool versions, test results, limitations and artifact digests. No release on missing mandatory evidence.

## Verification protocol

| Requirement | Test ID | Acceptance oracle |
|---|---|---|
| KC-AI-003-R01 | KC-AI-003-T01 | Resolve pinned revision and verify bytes against digest |
| KC-AI-003-R02 | KC-AI-003-T02 | Absent record yields UNKNOWN, not FAIL |
| KC-AI-003-R03 | KC-AI-003-T03 | Unapproved origin rejected before network access |

All tests MUST run against a pinned candidate revision. Missing evidence is NOT_RUN and blocks admission. Test fixtures MUST be synthetic and contain no production secrets.
