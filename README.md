# KaririCode AI Platform

[![CI](https://github.com/KaririCode-PHP/ai-platform/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/ai-platform/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![Status](https://img.shields.io/badge/status-runtime%20candidate-orange)](#limits)
[![ARFA](https://img.shields.io/badge/ARFA-1.3%20target-blue)](#conformance)
[![ASVS](https://img.shields.io/badge/ASVS-5.0%20target-blue)](SECURITY.md)
[![Spec](https://img.shields.io/badge/Spec-4.10.3%20review%20target-blue)](https://github.com/KaririCode-PHP/specification/tree/v4.10.3)

Provider-neutral model inference, bounded streaming, usage accounting and atomic budget reservation for KaririCode.

**Specification draft v0.3.0; PHP runtime candidates.**
The development branches implement parts of the platform under
`KaririCode\AI\Platform`. They are not admitted or published releases.
Do not infer production readiness from a green development workflow.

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

The reviewed development stack has three distinct candidate boundaries:

| Candidate | Implemented development scope |
| --- | --- |
| [P1–P4, PR #12](https://github.com/KaririCode-PHP/ai-platform/pull/12) | Synthetic bounded structured responses; reservation decisions and optional transactional Database storage; internal stream accounting, bounded tool-proposal data and two internal text-stream normalization adapters (Chat Completions and Anthropic Messages). |
| [Reservation identity, PR #13](https://github.com/KaririCode-PHP/ai-platform/pull/13) | Adds composite reservation-attempt identity and invocation-level budget controls. |
| [Governed inference, PR #14](https://github.com/KaririCode-PHP/ai-platform/pull/14) | Adds host-owned reserve, dispatch and settle composition through an explicit budget store. |

Only the capabilities present in the checked-out branch are available.
Provider responses and proposed tool arguments are untrusted data, not
authority. The branch-specific developments are not a published compatibility
promise. Embeddings, broader provider integration, local and hybrid inference,
and production observability and streaming are roadmap scope, not features
demonstrated by this candidate stack.

## Requirements

- PHP ^8.4, `kariricode/contract` ^2.17.2, `kariricode/exception` ^2.2.2
  and `kariricode/serializer` ^3.3.0, as declared in the current
  [Composer manifest](composer.json).
- `kariricode/database` ^5.1.1 is optional for the transactional budget
  store and is included in the development lock.
- Composer for installing a source checkout. Development evidence uses
  [KaririCode Specification 4.10.3](https://github.com/KaririCode-PHP/specification/tree/v4.10.3),
  ARFA 1.3, OWASP ASVS 5.0 and the official pinned DevKit. Python 3.10+
  is used for specification fixtures, not runtime inference.
- No mandatory Framework, DevKit runtime or remote provider dependency.
  The internal streaming loopback proofs use Service Client as a separate,
  pinned development integration, not a required Composer runtime dependency.

## Installation

The library is not a published, admitted Composer release. To try the
P1–P4 development candidate from its source branch, install its committed
dependencies:

```bash
git clone --branch work/ai-integration https://github.com/KaririCode-PHP/ai-platform.git
cd ai-platform
composer install --no-interaction --no-plugins --no-scripts
```

For a reproducible review use the exact candidate commit from the PR rather
than relying on a moving branch. The #13 and #14 branches add the capabilities
described above; they are not required for the following P1 example.

## Usage

This first example returns a deterministic book classification through the
real, bounded P1 model. It requires no provider account, credentials, network
request or paid inference. Save it as `example.php` in the source checkout and
run `php -d zend.assertions=1 -d assert.exception=1 example.php`.

```php
<?php
require_once getcwd() . '/vendor/autoload.php';

use KaririCode\AI\Platform\Chat\{BoundedChatModel, CapabilitySet, ChatCapability, ChatRequest, ChatStatus, StructuredValue};
use KaririCode\AI\Platform\Contract\{ChatProvider, SemanticRule};
use KaririCode\AI\Platform\Provider\{ProviderOutcome, ProviderResponse, ResponsePolicy};
use KaririCode\AI\Platform\Schema\{ObjectSchema, StringSchema};

$provider = new class implements ChatProvider {
    public function capabilities(): CapabilitySet
    {
        return new CapabilitySet(ChatCapability::StructuredResponse);
    }

    public function complete(ChatRequest $request): ProviderResponse
    {
        return new ProviderResponse(
            provider: 'synthetic',
            revision: 'fixed-1',
            outcome: ProviderOutcome::Completed,
            body: '{"category":"fiction"}',
        );
    }
};

$semantics = new class implements SemanticRule {
    public function accepts(StructuredValue $value): bool
    {
        return in_array($value->fields['category'] ?? null, ['fiction', 'nonfiction'], true);
    }
};

$model = new BoundedChatModel(
    provider: $provider,
    policy: new ResponsePolicy(provider: 'synthetic', revision: 'fixed-1', maxBytes: 256, maxDepth: 8),
    semantics: $semantics,
);

$result = $model->chat(new ChatRequest(
    prompt: 'Classify a synthetic book.',
    capability: ChatCapability::StructuredResponse,
    schema: new ObjectSchema(['category' => new StringSchema(minLength: 1, maxLength: 32)]),
));

assert($result->status === ChatStatus::Succeeded);
assert($result->value?->fields['category'] === 'fiction');
```

The host supplies the capability, structural constraints and semantic rule.
Only a valid completed response becomes a structured value. This example
does not reserve or settle a budget, contact a real provider or invoke a tool.
See [P1 pipeline evidence](docs/quality/P1-CHAT-PIPELINE.md) and
[P2 budget experiment and adapter](docs/quality/P2-BUDGET-EXPERIMENT.md)
for the separate boundaries.

The validator also reads the [budget](schemas/budget.json),
[usage](schemas/usage.json) and [engineering evidence](schemas/engineering-evidence.json)
schemas. An interrupted stream without authoritative usage remains unknown:
a reservation cannot be released by assuming zero consumption. To run the
synthetic record fixtures:

```bash
python3 -m venv .venv
source .venv/bin/activate
python3 -m pip install -r tools/requirements.txt
python3 tools/validate-schemas.py
```

## Limits

- The P1 model accepts only the structured-response capability. Its buffered
  limit is checked after the local provider returns, not a network transport
  deadline or allocation guarantee
  ([P1 pipeline evidence](docs/quality/P1-CHAT-PIPELINE.md)).
- Internal text-stream adapters normalize bounded text, not a general
  streaming or tool-execution API. They do not establish live provider
  connectivity, endpoint authentication, independent cancellation or
  production streaming admission. See the [POST loopback proof](docs/quality/P4-POST-COMPATIBILITY.md)
  and [Anthropic loopback proof](docs/quality/P4-ANTHROPIC-MESSAGES.md).
- Usage observations are not authoritative charges; unknown usage retains
  its hold. Currency and pricing authority, authentication, receipt
  validation and reconciliation remain host responsibilities
  ([budget experiment](docs/quality/P2-BUDGET-EXPERIMENT.md)).
- Proposed tool arguments are data only, never authorization to execute
  ([proposal stream](docs/quality/P3-TOOL-PROPOSAL-STREAM.md)).
- Embeddings, local and hybrid inference, other provider adapters, production
  evaluations and full runtime admission are still roadmap or unverified
  scope. JSON Schema fixtures cannot establish transactional or provider
  behavior. There is no admitted package or production-readiness claim.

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
| Specification 4.10.3 | Current engineering review target; manifest remains 4.9.0; admission pending |
| ARFA 1.3 | No level declared |
| ASVS 5.0 | No level declared |
| Draft fixture checks | See [local verification](docs/quality/DRAFT-VALIDATION.md) |
| Runtime quality, security and performance | Development evidence only; full admission BLOCKED |

See the [admission plan](docs/quality/ADMISSION.md), accepted
[P1 entry gate](docs/quality/P1-ENTRY-GATE.md), and individual development
evidence below. These records describe their measured revisions, not an
admission certificate for a successor. The current PR workflows pin the
admitted DevKit 1.14.0; its bundled Specification 4.10.1 is not the full
current review target. Documentation and schema validation do not certify
runtime admission.

## Compatibility

Public candidate types tagged `@api` are available in the source branches,
but no signed, admitted release establishes a stable API or wire-format
compatibility promise yet. Candidate schemas and signatures can change
between these drafts. Types marked `@internal` are not consumer APIs.
Compatibility begins with the first admitted release and follows Semantic
Versioning and Specification §32.3.

## Development

Use the verified official DevKit release pinned by the branch workflow and Composer, then run the same candidate checks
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
- [P1 chat pipeline](docs/quality/P1-CHAT-PIPELINE.md)
- [P2 budget transaction experiment and optional adapter](docs/quality/P2-BUDGET-EXPERIMENT.md)
- [P3 stream-budget and usage controls](docs/quality/P3-STREAM-BUDGET.md)
- [P3 tool-proposal stream](docs/quality/P3-TOOL-PROPOSAL-STREAM.md)
- [P4 Chat Completions POST loopback](docs/quality/P4-POST-COMPATIBILITY.md)
- [P4 Anthropic Messages loopback](docs/quality/P4-ANTHROPIC-MESSAGES.md)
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
