# KC-AI-006 — Agent Evals

Status: proposed normative draft v0.3.0 | Owner: `devkit` | Priority: P1

## Scope and baseline
Assurance and adoption review infrastructure. This baseline is structural or documentary evidence, not runtime certification.

## Normative requirements
- **KC-AI-006-R01** MUST separate deterministic checks from model judges.
- **KC-AI-006-R02** MUST record dataset/model/configuration revisions.
- **KC-AI-006-R03** MUST report uncertainty and repeated trials.

## Threat model
Judge bias; benchmark leakage; flaky model results. Treat model output and retrieved content as untrusted.

## Acceptance
Seeded fake runs; blinded holdout; repeated trials and confidence intervals. Each requirement MUST have a traceable test or explicit independent review record.

## Admission
Apply Specification 4.9.0 and ARFA 1.3 at the claimed conformance level; verify current DevKit gates without weakening them. Test PHP 8.4 and 8.5. Record commit SHA, tool versions, test results, limitations and artifact digests. No release on missing mandatory evidence.

## Verification protocol

| Requirement | Test ID | Acceptance oracle |
|---|---|---|
| KC-AI-006-R01 | KC-AI-006-T01 | Judge score cannot override failed deterministic gate |
| KC-AI-006-R02 | KC-AI-006-T02 | Dataset and model revisions present in every result |
| KC-AI-006-R03 | KC-AI-006-T03 | Repeated trials report sample count and interval; no unsupported certainty |

All tests MUST run against a pinned candidate revision. Missing evidence is NOT_RUN and blocks admission. Test fixtures MUST be synthetic and contain no production secrets.
