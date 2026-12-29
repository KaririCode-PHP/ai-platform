# Changelog

All notable changes are recorded here. This project uses Semantic Versioning
for released APIs and Conventional Commits.

## [Unreleased]
- Adopt published Exception 3.0.1 and Serializer 5.0.0 without changing the provider-neutral API or the formal performance baseline.

- Verify that a failed SQLite hold after governed dispatch preserves the reservation and prevents a second provider call for the same attempt.

- Verify host-signed, attempt-bound charge receipts with an optional database authority. Reconcile held reservations after restart without redispatch or usage-based billing.

- Skip unchanged account writes after tenant locking. Exercise reservation migrations, no-op counts and concurrent settlement on isolated MariaDB.

- Exercise the strict Service Client 6.0 stream candidate with a separate invocation ceiling and retry controls for retained and released reservations.
- Adopt the signed Serializer 4.0.1 for the existing strict JSON and canonicalization owner; preserve the provider-neutral API and the unchanged formal instruction baseline.

- Add a bounded internal Anthropic Messages text-only SSE adapter, with cumulative terminal usage, explicit named-event validation and shared loopback transport/accounting evidence. Unsupported features and unknown events fail closed. No live provider or released transport dependency.

- Traverse structured response values and closed object schemas iteratively without reducing the 512-container limit; upstream strict JSON traversal remains a separate Serializer obligation.
- Reconcile current admission guidance with the development runtime and admitted DevKit 1.13.0, retaining historical evidence and unresolved gates.
- Pin the signed DevKit 1.13.0 and its attested source; use Specification 4.10.0 as the development authority without declaring admission.
- Reject non-null audio deltas and malformed refusal values in the text-only Chat Completions stream.
- Permanently invalidate the original Chat Completions usage collector when a provider sequence is rejected; keep the durable charge hold.
- Move the bounded Chat Completions text adapter into Integration and run the existing transport probe against it.
- Exercise a development-only Chat Completions text stream adapter with 22 additional loopback cases.
- Distinguish local stream refusal from remote rejection in the P4 budget and transport probe.
- Verify the Service Client stream and unary interceptor boundary and record the four-package reuse review.
- Reuse Composer PSR-4 loading and Service Client error codes in the P4 experiment.
- Exercise bounded POST event streams against the Service Client candidate and SQLite in a loopback development probe.
- Persist the unknown charge before emitting terminal stream usage in the optional database adapter.
- Reject duplicate and malformed final usage reports before consuming stream accounting once.

- Exercise every byte split of UTF-8 and escaped surrogate pairs across interleaved proposals.
- Preserve individually observed final usage and output overruns without changing NEG-07 null accounting counts or unknown charge handling.
- Compose bounded interleaved argument buffers with cumulative stream capacity and all-or-nothing terminal parsing.
- Verify the signed DevKit tag and build provenance with a SHA-256-pinned independent CLI before any development gate.
- Bound cumulative normalized stream bytes and events, including empty events, with absorbing deadline or cancellation failure.
- Add an internal P3 terminal usage observation that preserves missing counts, real zero and output overruns without authorizing monetary settlement.

- Add an internal P3 bounded tool-argument buffer with fail-closed terminal and cancellation handling; no executable or admitted tool authority.

### Fixed

- Composer requires `ext-mbstring` and `ext-sodium`: the reservation checks call the first and the signature of the charge authority needs the second, so an installation without
  them failed at run time.
- Check blocked and ambiguous budget rows, protect the grammar boundary and simplify terminal observation handling. Terminate structured copying on stack exhaustion and schedule nested validation once per child.

- Revoke terminal usage after a rejected Chat Completions stream finalization, matching the Anthropic Messages fail-closed boundary on cancellation, expired or regressed observation time and repeated finalization.

- Keep the iterative object schema traversal within the Specification 4.10.1 cognitive complexity budget without changing closed-object validation.
- Keep budget accounting and stored reservation decoding within the normative complexity limit.
- Initialize the SQLite budget proof's WAL mode before starting concurrent connections.

### Added

- Persist P2 budget decisions with the optional KaririCode Database adapter on PostgreSQL and SQLite.

- Implement internal P2 budget decisions for exact reservations, uncertain charges, confirmed settlements and replay protection.

- Bound nesting checks by opening delimiters and reuse the structured decoder.

- Exercise the Serializer integration and fail-closed response precedence on clean checkouts.
- Add an isolated P2 budget reservation and settlement experiment with competing SQLite connections.

- Reject out-of-range decimal exponents in the P1 reference checker and cover signed integer zero.

- Preserve Unicode validation and enforce corpus checks under optimized Python.

- Implement the P1 synchronous chat boundary with explicit capability refusal,
  immutable structured results, host-owned response limits and four ordered
  validation gates. No live provider adapter or model-directed effects.

- Implement the bounded P1 structured-response schema gate using the official
  strict reader, fixed failure codes and independent synthetic test vectors.
  This is a partial runtime slice, not release admission.

- Accept the P1 entry gate, including the named synthetic consumer, current
  signed-release reuse review, native integer boundary and planned negative tests.
- Prepare the library manifest, dependency and DevKit locks, and Spec §31
  root quality configurations without adding runtime classes.

- Establish the English v0.3.0 draft specifications, acceptance oracles and
  component ownership before runtime implementation.
- Document the applicable KaririCode Specification and evidence requirements.
- Add the conformance blueprint v0.3.1 for coding agents: reuse map, code rules,
  delivery slices, negative tests, Devkit gate and accepted decisions.
- Accept ADR-002: strict JSON, the authorization port and streaming over POST go
  to the components that own them.
- Accept ADR-003: one admission baseline for the levels, error codes,
  documentation layout and security scan of the four AI packages.
- Link the eleven decisions of the blueprint to the records that bind them, here and
  in `mcp`, `ai-agent` and `ai-knowledge`.

### Changed

- Adopt the signed, admitted DevKit 1.14.0 and its first-party E-099
  cognitive complexity checks without weakening the existing thresholds.
  Remove the abandoned cognitive complexity tool from the engineering lock.

- Align the shared mechanism ADR and blueprint with the accepted AI Knowledge
  lineage canonicalization decision for K1; no runtime admission is implied.

- Move `docs/specifications/` to `docs/spec/`, the folder that KaririCode
  Specification §17.2 gives to specifications.
- Give ADR-001 the five sections of a decision record. Its decision is the same.
- Amend ADR-003 and D-07: a package declares its ARFA and ASVS levels only after the
  maintainer approves their evidence, and not in its first runtime pull request.
- Point the blueprint to `kariricode/serializer` 3.3.0 for strict JSON and
  canonical text, and allow that one concrete component in `require`, as ADR-002
  decides.

- Pin draft CI to the verified DevKit 1.12.1 release.

### Fixed

- Reject malformed Unicode scalar values in draft JSON fixtures before schema
  validation, including keys and nested strings. Preserve valid supplementary
  Unicode characters. No production parser or wire schema changes.

- Reject non-exact commit identifiers and artifact digests in engineering
  evidence, including a terminal linefeed accepted by some regex engines.

- Preserve exact numeric values in the draft budget and usage oracle, preventing
  fractional micro-units or token counts from rounding into valid integers.

No runtime API, public package or formal conformity level is released.
