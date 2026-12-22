# KC-AI-002 — Versioned Agent Skills

Status: proposed normative draft v0.3.0 | Owner: `devkit` | Priority: P0

## Scope and baseline
AgentSkillCommand and bundled SKILL.md. This baseline is structural or documentary evidence, not runtime certification.

## Normative requirements
- **KC-AI-002-R01** MUST emit version-bound skills with digest.
- **KC-AI-002-R02** MUST document trust boundaries.
- **KC-AI-002-R03** MUST never silently install skills.

## Threat model
Tampered skill; stale version; untrusted workspace. Treat model output and retrieved content as untrusted.

## Acceptance
Digest verification; reproducible export; no workspace writes. Each requirement MUST have a traceable test or explicit independent review record.

## Admission
Apply Specification 4.9.0 and ARFA 1.3 at the claimed conformance level; verify current DevKit gates without weakening them. Test PHP 8.4 and 8.5. Record commit SHA, tool versions, test results, limitations and artifact digests. No release on missing mandatory evidence.

## Verification protocol

| Requirement | Test ID | Acceptance oracle |
|---|---|---|
| KC-AI-002-R01 | KC-AI-002-T01 | Two exports of same release have identical SHA-256 |
| KC-AI-002-R02 | KC-AI-002-T02 | Untrusted workspace refuses executable guidance |
| KC-AI-002-R03 | KC-AI-002-T03 | Compare workspace before and after export; no changes |

All tests MUST run against a pinned candidate revision. Missing evidence is NOT_RUN and blocks admission. Test fixtures MUST be synthetic and contain no production secrets.
