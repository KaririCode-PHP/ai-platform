# ADR-001: Establish AI specification boundaries before runtime code

- Status: Proposed
- Date: 2026-12-22

## Context

The portfolio spans model infrastructure, protocol transport, orchestration and
retrieval. Early shared code would prematurely bind lifecycle, authority and
storage choices, making drift and circular coupling likely.

## Decision

Keep four repositories with distinct ownership. Consolidate the supplied
v0.1.0–v0.3.0 requirements and schemas, with explicit tests and pending runtime
oracles. Existing KaririCode contracts are the first reuse point. Keep
engineering evidence distinct from retrieval provenance. Use the current
Specification 4.9.0 and ARFA 1.3 as admission criteria; do not declare an
ARFA or ASVS level with only draft artifacts.

## Consequences

A first documentation commit does not establish a runtime API, Composer package,
protocol compatibility, benchmark or certification. Before implementation,
review the capability consumer, select a pinned toolchain, capture the original
baseline, and run the applicable gates. Every later implementation decision
requires evidence and its own focused ADR.

## Alternatives Considered

- **Write shared runtime code first.** Rejected: it would bind the lifecycle, the
  authority and the storage before any consumer shows what it needs.
- **Publish the PHP ports of the v0.2 and v0.3 references as the API.** Rejected:
  they are design sketches, and each interface needs a demonstrated consumer.
- **One package for the four domains.** Rejected: the four are optional, and an
  application would install all of them to use one.
- **Declare an ARFA or ASVS level from the drafts.** Rejected: a schema check proves
  the shape of a record, not the behavior of a runtime.

## References

- [Portfolio](../architecture/PORTFOLIO.md),
  [candidate capability boundaries](https://github.com/KaririCode-PHP/ai-platform/blob/a228d911f50c4d32d601aa338b13582185539b58/docs/architecture/CANDIDATE_PORTS.md) and
  [admission plan](https://github.com/KaririCode-PHP/ai-platform/blob/a228d911f50c4d32d601aa338b13582185539b58/docs/quality/ADMISSION.md).
- [KaririCode Specification 4.9.0 and ARFA 1.3](https://github.com/KaririCode-PHP/specification/tree/d65c082fabee0f950452ce92a07cff472a04cc9e).
- [KaririCode Contract](https://github.com/KaririCode-PHP/contract/tree/4a3263ef4f2353ec5f5e23020032aa49c144fd51).
