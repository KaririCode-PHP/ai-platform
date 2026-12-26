# KaririCode AI Platform

[![CI](https://github.com/KaririCode-PHP/ai-platform/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/ai-platform/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![Status](https://img.shields.io/badge/status-specification%20draft-orange)](#limits)
[![ARFA](https://img.shields.io/badge/ARFA-1.3%20target-blue)](#conformance)
[![ASVS](https://img.shields.io/badge/ASVS-5.0%20target-blue)](SECURITY.md)
[![Spec](https://img.shields.io/badge/Spec-4.10.0%20target-blue)](https://github.com/KaririCode-PHP/specification/tree/2e04f0f1a913da6c5cb54253953eaa80fae3eb3e)

Provider-neutral model inference, bounded streaming, usage accounting and atomic budget reservation for KaririCode.

**Specification draft v0.3.0.** Intended namespace: `KaririCode\AI\Platform`. No PHP API or Composer package has been released.

## Contents

- [Overview](#overview)
- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Limits](#limits)
- [Architecture](#architecture)
- [Ecosystem](#ecosystem)
- [Conformance](#conformance)
- [Compatibility](#compatibility)
- [Development](#development)
- [Documentation](#documentation)
- [Security](#security)
- [Contributing](#contributing)
- [Changelog](#changelog)
- [License](#license)

## Overview

The proposed component defines the following capabilities:

- Chat and embedding capability contracts, with explicit provider capability negotiation.
- Bounded streaming and structured responses: incomplete or invalid tool proposals never execute.
- Atomic budget reservation with integer micro-units, price revisions and explicit accounting states.
- Provider-neutral observability with redaction and bounded cardinality.

## Requirements

- PHP ^8.4 for the development runtime and local DevKit checks.
- [KaririCode Specification 4.10.0](https://github.com/KaririCode-PHP/specification/tree/2e04f0f1a913da6c5cb54253953eaa80fae3eb3e), ARFA 1.3 and OWASP ASVS 5.0 as admission targets.
- [KaririCode Contract](https://github.com/KaririCode-PHP/contract) for applicable shared abstractions.
- Python 3.10+ for specification fixtures only; no production dependency is introduced.

## Installation

This repository holds design artifacts and development runtime candidates.
It is not published on Packagist. To examine the default branch:

```bash
git clone https://github.com/KaririCode-PHP/ai-platform.git
cd ai-platform
```

The pre-release library manifest and development locks prepare the accepted
P1 slice. The bounded structured-response chat boundary is under development. See the
[P1 pipeline review](docs/quality/P1-CHAT-PIPELINE.md). The [P2 budget experiment](docs/quality/P2-BUDGET-EXPERIMENT.md) exercises internal reservation decisions under contention. No admitted
runtime package or published Composer package exists yet.

## Usage

The validator reads the [budget](schemas/budget.json), [usage](schemas/usage.json) and [engineering evidence](schemas/engineering-evidence.json) schemas. For example, an interrupted stream without authoritative usage must remain unknown: the reservation cannot be released by assuming zero consumption. Synthetic positive and negative fixtures exercise the record shapes.

```bash
python3 -m venv .venv
source .venv/bin/activate
python3 -m pip install -r tools/requirements.txt
python3 tools/validate-schemas.py
```

These commands exercise synthetic development fixtures without a provider account
or production credentials.

## Limits

Development candidates implement bounded chat, budget reservations and optional Database persistence, internal stream accounting and text-only Chat Completions and Anthropic Messages loopback adapters. Live provider integration, production streaming admission and a released PHP package remain unavailable. JSON Schema checks cannot establish atomicity, provider behavior or performance. This is not an admitted implementation.

## Architecture

Model capability contracts → provider adapters → bounded response and usage accounting. Authorization, orchestration and retrieval remain in their respective trusted boundaries.

Existing ecosystem contracts are reused before new abstractions are proposed.
Expected validation and authorization failures are domain Results; exceptional
failures follow the official Contract exception families. No model-generated
content grants permission, and no configuration secret has a default.

## Ecosystem

- [KaririCode MCP](https://github.com/KaririCode-PHP/mcp)
- [KaririCode AI Agent](https://github.com/KaririCode-PHP/ai-agent)
- [KaririCode AI Knowledge](https://github.com/KaririCode-PHP/ai-knowledge)
- [KaririCode Framework](https://github.com/KaririCode-PHP/framework)
- [KaririCode DevKit](https://github.com/KaririCode-PHP/devkit)

The four AI components are optional. Framework and Contract do not take
mandatory dependencies on them.

## Conformance

| Standard | Status |
| --- | --- |
| Specification 4.10.0 | Development target; manifest remains 4.9.0; admission pending |
| ARFA 1.3 | No level declared |
| ASVS 5.0 | No level declared |
| Draft fixture checks | See [local verification](docs/quality/DRAFT-VALIDATION.md) |
| Runtime quality, security and performance | Development evidence only; full admission BLOCKED |

See the [admission plan](docs/quality/ADMISSION.md) and the accepted
[P1 entry gate](docs/quality/P1-ENTRY-GATE.md). Documentation and schema
validation are not runtime certification.

## Compatibility

Draft schemas may change before the first approved release. No public PHP API,
wire-format compatibility promise or release tag exists. Future compatibility
is governed by Semantic Versioning and Specification §32.

## Development

Use the verified official DevKit and Composer, then run the same draft checks
locally before pushing:

```bash
composer validate --strict
composer audit --locked --abandoned=fail
kcode --no-docker docs:lint
kcode --no-docker secret:scan
python3 tools/validate-schemas.py
```

The [CI workflow](.github/workflows/ci.yml) verifies the pinned DevKit and runs
development checks on PHP 8.4 and 8.5, including quality, coverage, complexity,
mutation, security dependency audit, SBOM and applicable performance controls.
Full runtime admission also requires the owner-controlled security gate and
maintainer-approved level evidence.

## Documentation

- [Conformance blueprint for coding agents](docs/how-to/conformance-blueprint.md)
- [KC-AI-010 — AI Platform](docs/spec/KC-AI-010.md)
- [KC-AI-009 — AI Observability](docs/spec/KC-AI-009.md)
- [Accounting and streaming](docs/accounting-and-streaming.md)
- [Portfolio and all fourteen specification families](docs/architecture/PORTFOLIO.md)
- [Cross-component invariants](docs/architecture/INVARIANTS.md)
- [Candidate capability boundaries](docs/architecture/CANDIDATE_PORTS.md)
- [ADR-001 — Specification-first boundaries](docs/adr/ADR-001-specification-first.md)
- [ADR-002 — Owners of shared mechanisms](docs/adr/ADR-002-shared-mechanism-owners.md)
- [ADR-003 — Admission baseline](docs/adr/ADR-003-admission-baseline.md)
- [Traceability](tests/traceability.csv)
- [Portfolio index](https://github.com/KaririCode-PHP/ai-platform/blob/main/docs/architecture/PORTFOLIO.md)
- [Admission plan](docs/quality/ADMISSION.md)
- [Local draft validation](docs/quality/DRAFT-VALIDATION.md)

## Security

Report vulnerabilities privately as described in [SECURITY.md](SECURITY.md).
No runtime ASVS claim is made.

## Contributing

Follow [AGENTS.md](AGENTS.md), the KaririCode Specification and Conventional
Commits. Open a focused pull request with evidence; do not bypass gates or
claim results that were not executed.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

[MIT](LICENSE).
