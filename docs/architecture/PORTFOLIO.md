# The four KaririCode AI libraries

This page says which library owns what, where each specification is, and which decisions bind all four. Each
library is optional and can be used without the others.

## Who owns what

| Library | Namespace | Responsibility |
|---|---|---|
| [`kariricode/ai-platform`](https://github.com/KaririCode-PHP/ai-platform) | `KaririCode\AI\Platform` | Ask a model for a structured answer, check it, and account for its cost |
| [`kariricode/mcp`](https://github.com/KaririCode-PHP/mcp) | `KaririCode\Mcp` | The Model Context Protocol: tools that an application registers, their discovery and their authorization |
| [`kariricode/ai-agent`](https://github.com/KaririCode-PHP/ai-agent) | `KaririCode\AI\Agent` | A run in bounded steps: proposals, approvals, checkpoints and reconciliation |
| [`kariricode/ai-knowledge`](https://github.com/KaririCode-PHP/ai-knowledge) | `KaririCode\AI\Knowledge` | Retrieval inside one tenant, with the origin of every passage |

No library of the four requires another one, and neither Framework nor Contract requires any of them. An application
connects them. What two of them share goes through `kariricode/contract`. No library depends on DevKit at run time.

## Where each specification is

| Family | Subject | Owner | Text |
|---|---|---|---|
| KC-AI-001 | Agentic guidance | DevKit | [here](../spec/KC-AI-001.md) |
| KC-AI-002 | Versioned skills | DevKit | [here](../spec/KC-AI-002.md) |
| KC-AI-003 | Engineering knowledge API | DevKit and Documentation | [here](../spec/KC-AI-003.md) |
| KC-AI-004 | Development MCP | DevKit | [here](../spec/KC-AI-004.md) |
| KC-AI-005 | Runtime inspector | CLI and Runtime | [here](../spec/KC-AI-005.md) |
| KC-AI-006 | Agent evaluations | DevKit | [here](../spec/KC-AI-006.md) |
| KC-AI-007 | Application MCP | MCP | [mcp](https://github.com/KaririCode-PHP/mcp/blob/main/docs/spec/KC-AI-007.md) |
| KC-AI-008 | Agent authorization | Authorization and Contract | [here](../spec/KC-AI-008.md) |
| KC-AI-009 | AI observability | Observability and AI Platform | [here](../spec/KC-AI-009.md) |
| KC-AI-010 | AI platform | AI Platform | [here](../spec/KC-AI-010.md) |
| KC-AI-011 | Agent orchestration | AI Agent | [ai-agent](https://github.com/KaririCode-PHP/ai-agent/blob/main/docs/spec/KC-AI-011.md) |
| KC-AI-012 | AI knowledge | AI Knowledge | [ai-knowledge](https://github.com/KaririCode-PHP/ai-knowledge/blob/main/docs/spec/KC-AI-012.md) |
| KC-AI-013 | Agent documentation | Documentation and CLI | [here](../spec/KC-AI-013.md) |
| KC-AI-014 | Agentic security assurance | DevKit and Authorization | [here](../spec/KC-AI-014.md) |

The drafts that other components own are kept here because their owners do not hold the text yet. They ask nothing
of those repositories, and they say nothing about what those components do today. A draft moves when its owner takes
it up, and this table then links to it.

## Decisions that bind the four libraries

The maintainer accepted these on 2026-12-22. The linked record is the decision; the table only finds it.

| ID | Decision | Record |
|---|---|---|
| D-01 | `mcp` speaks the protocol with a codec of its own | [mcp ADR-002][adr-codec] |
| D-02 | `kariricode/serializer` owns the strict JSON reader and the canonical text of RFC 8785 | [ADR-002][adr-shared], [Serializer ADR-010][adr-json], [Knowledge ADR-002][adr-lineage] |
| D-03 | The `Authorizer` port is proposed to Contract. Until then each library has an adapter in `Integration/` | [ADR-002][adr-shared] |
| D-04 | The idempotency key of a tool call travels as a `_meta` key under `org.kariricode/` | [mcp ADR-003][adr-key] |
| D-05 | A stream opened by a POST belongs to `kariricode/service-client` | [ADR-002][adr-shared] |
| D-06 | Each library has its own block of error codes | [ADR-003][adr-baseline] |
| D-07 | ARFA level 1 and ASVS level 2, with level 3 for the isolation of tenants. A library declares its levels with its first release, after the maintainer has approved the evidence | [ADR-003][adr-baseline] |
| D-08 | Waiting for an approval or for a reconciliation is not a stored state of a run | [Agent ADR-001][adr-waiting] |
| D-09 | Vector search is exact first | [Knowledge ADR-001][adr-search] |
| D-10 | Specifications live in `docs/spec/`, and a decision record has five sections | [ADR-003][adr-baseline] |
| D-11 | The maintainer writes the policy of the security scan, outside of the scanned tree | [ADR-003][adr-baseline] |

[INVARIANTS.md](INVARIANTS.md) holds the rules that all four libraries keep.

## What belongs to the application

A library cannot do these, and none of the four claims to:

- identify the person and the tenant, and decide what they may do;
- choose the provider, the prices and the limits of an account;
- confirm that a provider billed a call;
- make an effect in another system happen exactly once. An outbox delivers a message at least once;
- undo an effect. An emergency stop prevents the next one.

[adr-shared]: ../adr/ADR-002-shared-mechanism-owners.md
[adr-baseline]: ../adr/ADR-003-admission-baseline.md
[adr-codec]: https://github.com/KaririCode-PHP/mcp/blob/9efe6d0c1e6e851c557043270ce7ca163d5a2d27/docs/adr/ADR-002-protocol-codec.md
[adr-key]: https://github.com/KaririCode-PHP/mcp/blob/9efe6d0c1e6e851c557043270ce7ca163d5a2d27/docs/adr/ADR-003-idempotency-key.md
[adr-waiting]: https://github.com/KaririCode-PHP/ai-agent/blob/7a08561f0e0b045b1fa4a861a29a9684ac7276c0/docs/adr/ADR-001-derived-waiting.md
[adr-search]: https://github.com/KaririCode-PHP/ai-knowledge/blob/f8211ff4750ae6e459fb4424f704e35be4c99168/docs/adr/ADR-001-exact-search-first.md
[adr-json]: https://github.com/KaririCode-PHP/serializer/blob/0e0b60c4c934fe565af17bbe3b0ccec122b3ac6b/docs/adr/ADR-010-strict-json-and-one-canonical-text.md
[adr-lineage]: https://github.com/KaririCode-PHP/ai-knowledge/blob/664f7b700a30e5b1dab970abbcc690e57c5bd7c0/docs/adr/ADR-002-lineage-canonicalization.md
