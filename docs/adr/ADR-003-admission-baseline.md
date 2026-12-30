# ADR-003: Set one admission baseline for the four AI packages

- Status: Accepted
- Date: 2026-12-22
- Amended: 2026-12-22. Decision 1 now waits for evidence
- The maintainer approved the two levels for the four libraries on 2026-12-30, each with its first release

## Context

A package that starts its runtime aims at some level, claims its error codes,
follows the documentation layout and is scanned under somebody's policy. Four packages that settle this one by one would diverge. The KaririCode
Specification 4.9.0 already fixes part of the answer:

- A component declares an ARFA level and an ASVS level (§4), and
  `kcode spec:check` fails without both.
- Specifications live in `docs/spec/` (§17.2). The four repositories use
  `docs/specifications/`.
- The policy and the configuration of a security scan come from the component
  owner, and no file of the scanned tree can relax them (§24.3).

## Decision

1. **Levels.** Each package aims at ARFA 1.3 level 1 and ASVS 5.0 level 2, and at
   level 3 for tenant isolation, as §22 says. It declares a level in
   `extra.kariricode` of its `composer.json` only after the maintainer approves
   the evidence for that level. Neither the first runtime pull request nor the
   end of a slice is evidence.
2. **Error codes.** Each package claims one block in the registry of
   `kariricode/exception`:

   | Package | Block | Prefix |
   | --- | --- | --- |
   | `kariricode/mcp` | 5600–5699 | `MCP` |
   | `kariricode/ai-platform` | 5700–5799 | `AIP` |
   | `kariricode/ai-agent` | 5800–5899 | `AIA` |
   | `kariricode/ai-knowledge` | 5900–5999 | `AIK` |

3. **Documentation.** Each repository moves `docs/specifications/` to
   `docs/spec/`, and each decision record has the five sections of this one.
   Both are done before the first runtime pull request.
4. **Security scan.** The maintainer writes the configuration and the policy of
   `kcode security:scan` and keeps them outside the scanned tree. An agent does
   not write them.

## Consequences

- The declared status does not change today. The README files keep "No level
  declared" until the maintainer approves the evidence.
- Until then `kcode spec:check` fails on these two points. A package runs it
  apart from its other gates, and any other failure of it still fails the build.
- ASVS level 2 contains level 1: 253 requirements in total. `SECURITY.md` maps
  the ones that apply, each with the test that verifies it.
- A block is taken only when its claim is merged in `kariricode/exception`.
  Until then another component can claim it.
- Links to `docs/specifications/` on `main` break when the folder moves. Links
  pinned to a commit keep working.
- Without the maintainer's policy the scan is `incomplete`, which never passes,
  so no package can be released before that policy exists.

## Alternatives Considered

- **ARFA level 3 for `mcp`, a long-lived process, and for `ai-platform`, which
  streams.** Rejected: a component declares the level of the runtime its own
  code needs (§4). `kariricode/sse`, `kariricode/websocket` and
  `kariricode/service-client` declare level 1. A package whose own code comes to
  need a worker runtime declares 3.
- **Declare the levels in the first runtime pull request.** This record said so
  at first. Rejected: the declaration would come before any test of the
  requirements that it stands for. Criterion C9 of slice M1 of `mcp` sets the
  order.
- **ASVS level 1.** Rejected: these packages decide access across tenants, and
  the cross-tenant requirement, V8.4.1, is level 2.
- **ASVS level 3 for every requirement.** Rejected for now: 92 more
  requirements, before any consumer asks for them.
- **An exception to §17.2 that keeps `docs/specifications/`.** Rejected: 57 of
  the 59 public repositories checked on 2026-12-22 use `docs/spec/`, and none
  uses the other name.
- **A scan policy written by the agent that writes the code.** Rejected: the
  agent would decide its own exceptions.

## References

- [Conformance blueprint](https://github.com/KaririCode-PHP/ai-platform/blob/a228d911f50c4d32d601aa338b13582185539b58/docs/how-to/conformance-blueprint.md), decisions D-06,
  D-07, D-10 and D-11.
- [Admission plan](https://github.com/KaririCode-PHP/ai-platform/blob/a228d911f50c4d32d601aa338b13582185539b58/docs/quality/ADMISSION.md).
- KaririCode Specification 4.9.0:
  [§4](https://github.com/KaririCode-PHP/specification/blob/d65c082fabee0f950452ce92a07cff472a04cc9e/spec/01-Foundations.md),
  [§17.2](https://github.com/KaririCode-PHP/specification/blob/d65c082fabee0f950452ce92a07cff472a04cc9e/spec/03-Code-Standardization.md),
  [§22 and §24.3](https://github.com/KaririCode-PHP/specification/blob/d65c082fabee0f950452ce92a07cff472a04cc9e/spec/04-Security.md).
- [Exception code registry](https://github.com/KaririCode-PHP/exception/blob/eead380897b5b3262349725f5ee84531e35996f9/CODE-BLOCKS.md),
  where 5600–5999 was the lowest free range on 2026-12-22.
- [OWASP ASVS 5.0](https://github.com/OWASP/ASVS/tree/master/5.0).
