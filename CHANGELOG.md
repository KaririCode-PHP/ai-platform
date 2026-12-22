# Changelog

All notable changes are recorded here. This project uses Semantic Versioning
for released APIs and Conventional Commits.

## [Unreleased]

### Added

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

- Move `docs/specifications/` to `docs/spec/`, the folder that KaririCode
  Specification §17.2 gives to specifications.
- Give ADR-001 the five sections of a decision record. Its decision is the same.

No runtime API, public package or formal conformity level is released.
