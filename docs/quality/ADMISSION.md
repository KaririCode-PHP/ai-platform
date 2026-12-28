# Admission plan

The normative development target is [Specification 4.10.0](https://github.com/KaririCode-PHP/specification/tree/2e04f0f1a913da6c5cb54253953eaa80fae3eb3e)
(§§8, 17, 19, 24, 29–32), ARFA 1.3 and OWASP ASVS 5.0. The manifest retains
the previous 4.9.0 declaration. No ARFA or ASVS level is declared before
maintainer-approved evidence, as required by [ADR-003](../adr/ADR-003-admission-baseline.md).
This plan is not a release admission record.

The development branch contains the bounded P1 chat boundary, the P2
in-memory ledger and optional Database persistence, internal P3 stream
usage and tool-proposal controls, and internal P4 text-stream adapters for Chat Completions and Anthropic Messages.
The [P4 compatibility experiment](P4-POST-COMPATIBILITY.md) uses a pinned
Service Client development candidate, not an admitted transport release.
Live provider capability, production dispatch and full runtime admission
remain unverified.

| Gate | Required runtime outcome | Development status |
| --- | --- | --- |
| Documentation | Complete spec, coherent contracts, valid examples and links | Development documentation checks executed; continued review required |
| Quality | PHPUnit, coverage floors, PHPStan max, Psalm 1, PER-CS 3.0, complexity, conformance | Development suite executed; production conformance remains open |
| Mutation | Domain MSI and covered MSI at least 80% | Development mutation campaign executed; exact candidate evidence required |
| Performance | Algorithmic audit; measured lanes when required, reproducible benchmark | Development audit and measured controls executed; release scope not admitted |
| Security | Official security scan and secret scan; applicable ASVS evidence | Dependency audit and secret scan executed; owner-controlled G6 and ASVS remain BLOCKED |
| Architecture | ARFA reviewer and behavioral evidence, fail-closed admission | No level declared; admission BLOCKED |
| Supply chain | Pinned tools/locks; verified PHAR; read-only CI; SHA-pinned actions; dependency audit, SBOM, admitted artifact provenance and signed tag | Development tool provenance verified; AI Platform release NOT_RUN |

The exact [DevKit adoption candidate CI](https://github.com/KaririCode-PHP/ai-platform/actions/runs/51972903007)
passed both PHP 8.4 and 8.5 on commit `8fc595203b10355c335ed5bdca25013972123d72`.
That evidence does not automatically transfer to a later candidate. It also
does not replace independently maintained security policy or level approval.

## Development CI provenance

The development workflow verifies the admitted DevKit 1.13.0 PHAR before
executing it: the versioned signed tag object, exact source commit, PHAR and
bundle digests, and the build attestation restricted to the official DevKit
main-branch CI workflow and GitHub-hosted runners. It uses a GitHub CLI 2.108.0
Linux amd64 archive pinned to the SHA-256 published in the official release
asset metadata, not an ambient verifier. The archive digest is the reviewed
bootstrap trust input, not a separate affirmation of CLI artifact attestation.
The [official DevKit release documentation](https://github.com/KaririCode-PHP/devkit/blob/bc3bd674e5ec4aa685ead489cbe4174bf8d12015/docs/RELEASES.md)
explains the consumer verification process. Runtime and DevKit dependency
locks and development gates are unchanged.

The released DevKit embeds Specification 4.10.0. Its current check reports
the older manifest declaration and missing ARFA/ASVS levels. Do not treat
those findings, or a green development workflow, as admission.

For release, record individual commands, exit codes, normative budgets,
measured values, raw evidence, candidate identity and provenance, including
manual G2/G3 review and owner-controlled G6. Use official commands discovered
from the pinned DevKit; no gate, baseline or threshold may be relaxed to
manufacture a pass.

## Serializer 4.0.1 dependency verification

Composer 2.11.4 resolved and installed the published v4.0.1 archive at
source `ea9933f7cb4df7059df6058733715f198a2798ad`, retaining the existing
Contract, Exception and Database package versions. With the admitted DevKit
1.14.2 and PHP 8.4.29, the complete test suite passed (1,680 tests / 8,553
assertions), PHPStan maximum and Psalm level 1 passed. The unchanged formal
Cachegrind benchmark (Valgrind 3.24.0, baseline PHP 8.4.29, tolerance 1%)
measured 11,565,080 instructions in OPcache (−11.01%) and 8,820,284 in JIT
(−19.10%), with zero GC runs. These measurements use the dependency-change
working tree based on `9a502d3`, not a new admission verdict. The currently
published Serializer still restricts Exception to 2.x; its independent
compatibility candidate is [Serializer PR 25](https://github.com/KaririCode-PHP/serializer/pull/25).
No runtime source, benchmark, baseline or gate was weakened. Fresh CI,
full mutation and admission are still required.

The AI-002 stack (PR #13, based on `ee939fc`) independently passed the
same dependency migration: 1,690 tests / 8,618 assertions, PHPStan and
Psalm, style, 163 methods within complexity budgets, 44 files with zero
performance-audit findings, documentation and secret scan. Its formal
lanes measured 11,565,083 and 8,820,288 instructions (−11.01% and −19.10%).
The merge preserves the original AI-002 runtime and test source, and
retains both parent histories. Exact merged-candidate CI remains required.

The AI-003 stack (PR #14, based on `af136cb`) independently passed the
same migration: 1,703 tests / 8,738 assertions, PHPStan and Psalm, style,
184 methods within complexity budgets, 50 files with zero performance-audit
findings, documentation and secret scan. Its formal lanes measured
11,565,083 and 8,820,284 instructions (−11.01% and −19.10%). No runtime or
test source changed relative to that branch; both parent histories are
retained. Exact merged-candidate CI remains required.
