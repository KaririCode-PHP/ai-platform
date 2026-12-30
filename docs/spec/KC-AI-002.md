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

## Verification protocol

| Requirement | Test ID | Acceptance oracle |
|---|---|---|
| KC-AI-002-R01 | KC-AI-002-T01 | Two exports of same release have identical SHA-256 |
| KC-AI-002-R02 | KC-AI-002-T02 | Untrusted workspace refuses executable guidance |
| KC-AI-002-R03 | KC-AI-002-T03 | Compare workspace before and after export; no changes |

Test fixtures MUST be synthetic and contain no production secrets.
