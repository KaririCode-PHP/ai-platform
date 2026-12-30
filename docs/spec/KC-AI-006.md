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

## Verification protocol

| Requirement | Test ID | Acceptance oracle |
|---|---|---|
| KC-AI-006-R01 | KC-AI-006-T01 | Judge score cannot override failed deterministic gate |
| KC-AI-006-R02 | KC-AI-006-T02 | Dataset and model revisions present in every result |
| KC-AI-006-R03 | KC-AI-006-T03 | Repeated trials report sample count and interval; no unsupported certainty |

Test fixtures MUST be synthetic and contain no production secrets.
