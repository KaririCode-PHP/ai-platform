# KaririCode AI: portfolio specification

Status: proposed draft v0.3.0; not a released API, runtime implementation, or conformity claim.

## Ownership and dependency direction

| Component | Composer name reserved for future implementation | PHP namespace | Responsibilities |
| --- | --- | --- | --- |
| [AI Platform](https://github.com/KaririCode-PHP/ai-platform) | `kariricode/ai-platform` | `KaririCode\AI\Platform` | Model inference, capabilities, bounded streaming, usage and budget |
| [MCP](https://github.com/KaririCode-PHP/mcp) | `kariricode/mcp` | `KaririCode\Mcp` | Application protocol boundary, discovery, tool registration and authorization |
| [AI Agent](https://github.com/KaririCode-PHP/ai-agent) | `kariricode/ai-agent` | `KaririCode\AI\Agent` | Bounded state machine, orchestration, checkpoints and reconciliation |
| [AI Knowledge](https://github.com/KaririCode-PHP/ai-knowledge) | `kariricode/ai-knowledge` | `KaririCode\AI\Knowledge` | Tenant-scoped retrieval, immutable lineage, evidence and citations |

All four are optional. Framework and Contract MUST NOT depend on AI packages.
Cross-component interactions MUST use official KaririCode Contract abstractions
where available. AI-specific ports are proposals until their consumers and
compatibility have been demonstrated. Do not introduce circular dependencies
or a production dependency on DevKit. Runtime adapters are isolated from domain
logic. MCP does not depend on a model provider. AI Agent and Knowledge may
consume the Platform's chat/embedding capabilities through approved ports,
not through concrete implementations.

Existing Contract interfaces at the audited revision include
`Context\ContextStorage`, `Security\Identity`, `DI\ServiceProvider`,
`Configuration\ConfigProvider`, `Resilience\CircuitBreaker`,
`Resilience\RateLimiter`, `Resilience\RetryPolicy`,
`Processor\Pipeline` and `ImmutableValue`. Authorization's local Authorizer
is not automatically promoted. A Service Client compatibility spike precedes
any transport selection.

## Specification index

| Requirement family | Owner | Canonical specification |
| --- | --- | --- |
| KC-AI-001 | DevKit | [Agentic guidance](../specifications/KC-AI-001.md) |
| KC-AI-002 | DevKit | [Versioned skills](../specifications/KC-AI-002.md) |
| KC-AI-003 | DevKit and Documentation | [Engineering knowledge API](../specifications/KC-AI-003.md) |
| KC-AI-004 | DevKit | [Development MCP](../specifications/KC-AI-004.md) |
| KC-AI-005 | CLI and Runtime | [Runtime inspector](../specifications/KC-AI-005.md) |
| KC-AI-006 | DevKit | [Agent evaluations](../specifications/KC-AI-006.md) |
| KC-AI-007 | MCP | [Application MCP](https://github.com/KaririCode-PHP/mcp) |
| KC-AI-008 | Authorization and Contract | [Agent authorization](../specifications/KC-AI-008.md) |
| KC-AI-009 | Observability and AI Platform | [AI observability](../specifications/KC-AI-009.md) |
| KC-AI-010 | AI Platform | [AI platform](../specifications/KC-AI-010.md) |
| KC-AI-011 | AI Agent | [Agent orchestration](https://github.com/KaririCode-PHP/ai-agent) |
| KC-AI-012 | AI Knowledge | [AI knowledge](https://github.com/KaririCode-PHP/ai-knowledge) |
| KC-AI-013 | Documentation and CLI | [Agent documentation](../specifications/KC-AI-013.md) |
| KC-AI-014 | DevKit and Authorization | [Agentic security assurance](../specifications/KC-AI-014.md) |

The proposals owned by existing components are retained here for coordination.
They do not authorize unsolicited changes to those repositories or claim their
current implementation satisfies them. Evaluations stay in DevKit until
independent reuse establishes a reason to extract them.

## Architecture layers

A: wire schemas, invariants and proposed contracts; no infrastructure.
B: concrete adapters, runtime limits, transaction/outbox/inbox, tracing and
provider-specific streaming semantics. A transactional outbox cannot guarantee
exactly-once effects at an external peer.
C: infrastructure/governance, OAuth and non-human identities, independently
authorized high-impact actions, step-up authentication where required, emergency
stop and tamper-evident audit retention. Emergency stop prevents new effects;
it cannot undo completed ones.

## Source baselines

- [Specification 4.9.0 and ARFA 1.3](https://github.com/KaririCode-PHP/specification/tree/d65c082fabee0f950452ce92a07cff472a04cc9e).
- [Contract](https://github.com/KaririCode-PHP/contract/tree/4a3263ef4f2353ec5f5e23020032aa49c144fd51).
- [DevKit candidate source](https://github.com/KaririCode-PHP/devkit/tree/2b828d31156fefd12c078f61a3f5ed65e0663ec9). A commit is not a published verified PHAR.
- v0.1.0 source bundle SHA-256: `07a1b7b998ae9c9dc4107b96b65b5459f45fc383f5ca43b00bfc03ed71a0eb01`.
- v0.2.0 source bundle SHA-256: `408f1210b53fb623a08b60648a6ddcc49b7c70f054609abd4cf3315091e8ebd6`.
- v0.3.0 reference generator supplied by the maintainer on 2026-12-22; its changes are integrated and reviewed, not treated as an already validated release.

The source bundle referred to Specification 4.8.1, but the pinned commit
identifies itself as 4.9.0. This draft corrects that discrepancy.
All original requirement IDs and acceptance oracles remain in the traceability
index. New schema tests prove shape, not execution semantics.
