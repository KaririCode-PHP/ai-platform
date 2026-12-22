# KC-AI-013 — Agent Documentation

Status: proposed normative draft v0.3.0 | Owner: `documentation + cli` | Priority: P0

## Scope and baseline
Knowledge bridge and portal; CLI generators. This baseline is structural or documentary evidence, not runtime certification.

## Normative requirements
- **KC-AI-013-R01** MUST publish versioned human and machine guidance from same sources.
- **KC-AI-013-R02** MUST provide runnable examples.
- **KC-AI-013-R03** MUST state explicit prerequisites.
- **KC-AI-013-R04** MUST never invent commands.

## Threat model
Version drift; broken links; misleading examples. Treat model output and retrieved content as untrusted.

## Acceptance
Build and link checks; clean-room copy-paste execution. Each requirement MUST have a traceable test or explicit independent review record.

## Admission
Apply Specification 4.9.0 and ARFA 1.3 at the claimed conformance level; verify current DevKit gates without weakening them. Test PHP 8.4 and 8.5. Record commit SHA, tool versions, test results, limitations and artifact digests. No release on missing mandatory evidence.

## Verification protocol

| Requirement | Test ID | Acceptance oracle |
|---|---|---|
| KC-AI-013-R01 | KC-AI-013-T01 | Human and machine output share revision and source digest |
| KC-AI-013-R02 | KC-AI-013-T02 | Examples run in clean checkout |
| KC-AI-013-R03 | KC-AI-013-T03 | Missing prerequisite reported before execution |
| KC-AI-013-R04 | KC-AI-013-T04 | Every documented command resolves in installed CLI |

All tests MUST run against a pinned candidate revision. Missing evidence is NOT_RUN and blocks admission. Test fixtures MUST be synthetic and contain no production secrets.
