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
