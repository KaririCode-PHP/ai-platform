# KaririCode AI Platform

**Namespace:** `KaririCode\AI\Platform`  
**Status:** specification draft v0.3.0 (not an implementation or a released package).

AI Platform defines the provider-neutral boundary for language models, chat,
embeddings, bounded streaming, structured results, usage accounting and
atomic budget reservation in the KaririCode ecosystem.

## Specifications

| Document | Scope |
| --- | --- |
| [Portfolio specification](docs/architecture/PORTFOLIO.md) | All fourteen specification families and ownership |
| [Cross-component invariants](docs/architecture/INVARIANTS.md) | Shared security, authority and reliability |
| [Candidate capability boundaries](docs/architecture/CANDIDATE_PORTS.md) | Design sketches; no PHP API |
| [KC-AI-010](docs/specifications/KC-AI-010.md) | Model capabilities, streaming, structured output, budget and usage |
| [KC-AI-009](docs/specifications/KC-AI-009.md) | AI observability and cost provenance |
| [Accounting and streaming invariants](docs/accounting-and-streaming.md) | Wire records and semantic obligations |

Machine-readable contract drafts: [budget](schemas/budget.json) and
[usage](schemas/usage.json), and [engineering evidence](schemas/engineering-evidence.json). Positive and negative examples are synthetic.
The contracts intentionally do not expose live API credentials or provider
endpoints.

## Ecosystem boundaries

- Core model ports are provider-neutral. Provider-specific behavior belongs in adapters.
- Reuse the official KaririCode Contract where existing contracts apply; keep
  Service Client transport and Resilience adapters outside the model core.
- Agent orchestration and authorization are not model inference responsibilities.
  The [AI Agent](https://github.com/KaririCode-PHP/ai-agent) may consume model ports;
  the [AI Knowledge](https://github.com/KaririCode-PHP/ai-knowledge) component may
  consume embedding ports. The [MCP](https://github.com/KaririCode-PHP/mcp)
  component remains independent of model inference.
- No model-generated proposal receives authority to perform effects by itself.

## Local verification

The schema fixtures can be checked without a provider account:

```sh
python3 -m pip install -r tools/requirements.txt
python3 tools/validate-schemas.py
```

The validator uses JSON Schema Draft 2020-12, rejects duplicate JSON object
keys, asserts date-time formats, and checks positive and negative fixtures.
The Python dependency is a development-only reference validator for JSON
Schema; no production dependency is introduced.

The [traceability table](tests/traceability.csv) deliberately leaves runtime
requirements at `NOT_RUN`. Schema fixture success does not demonstrate
provider behavior, atomicity, security, ARFA, latency or release admission.

The implementation must satisfy the applicable KaririCode Specification
4.9.0, ARFA 1.3 and official DevKit requirements, with PHP 8.4 and 8.5
validation. No implementation or formal conformance is asserted at this stage.

The v0.2.0 source referred to Specification 4.8.1; the reviewed pinned
Specification revision `d65c082fabee0f950452ce92a07cff472a04cc9e`
identifies version 4.9.0. This draft uses 4.9.0 for prospective admission.

See the [admission plan](docs/quality/ADMISSION.md) and [portfolio ADR](docs/adr/ADR-001-specification-first.md).

The [local draft validation](docs/quality/DRAFT-VALIDATION.md) records what was actually checked.
