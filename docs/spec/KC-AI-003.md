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

## Verification protocol

| Requirement | Test ID | Acceptance oracle |
|---|---|---|
| KC-AI-003-R01 | KC-AI-003-T01 | Resolve pinned revision and verify bytes against digest |
| KC-AI-003-R02 | KC-AI-003-T02 | Absent record yields UNKNOWN, not FAIL |
| KC-AI-003-R03 | KC-AI-003-T03 | Unapproved origin rejected before network access |

Test fixtures MUST be synthetic and contain no production secrets.
