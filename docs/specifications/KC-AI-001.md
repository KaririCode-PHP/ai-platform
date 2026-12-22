# KC-AI-001 — Agentic Guidance

Status: proposed normative draft v0.3.0 | Owner: `devkit` | Priority: P0

## Scope and baseline
Existing CLI JSON and AGENTS.md. This baseline is structural or documentary evidence, not runtime certification.

## Normative requirements
- **KC-AI-001-R01** MUST provide versioned command discovery.
- **KC-AI-001-R02** MUST distinguish tool execution success from gate success.
- **KC-AI-001-R03** MUST bind guidance to installed version.

## Threat model
Unknown command or schema version; failed gate reported as success. Treat model output and retrieved content as untrusted.

## Acceptance
Golden JSON fixtures; incompatible version rejection. Each requirement MUST have a traceable test or explicit independent review record.

## Admission
Apply Specification 4.9.0 and ARFA 1.3 at the claimed conformance level; verify current DevKit gates without weakening them. Test PHP 8.4 and 8.5. Record commit SHA, tool versions, test results, limitations and artifact digests. No release on missing mandatory evidence.

## Verification protocol

| Requirement | Test ID | Acceptance oracle |
|---|---|---|
| KC-AI-001-R01 | KC-AI-001-T01 | Discover commands from installed binary; unknown major rejected |
| KC-AI-001-R02 | KC-AI-001-T02 | Exit 0 with passed=false remains failed gate |
| KC-AI-001-R03 | KC-AI-001-T03 | Skill version mismatch blocks automatic guidance |

All tests MUST run against a pinned candidate revision. Missing evidence is NOT_RUN and blocks admission. Test fixtures MUST be synthetic and contain no production secrets.
