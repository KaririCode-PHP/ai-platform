# QD-V4120-COMPLIANCE: kariricode/ai-platform

Quality record of version 0.1.0 against KaririCode Specification 4.12.0 (§29.4).
The gates ran on 2026-12-30 on revision [`762987816`](https://github.com/KaririCode-PHP/ai-platform/commit/762987816a802d20c0cf91132ce6330a88795d05),
with PHP 8.4.29, the official KaririCode DevKit 1.15.0 (`kcode.phar`, SHA-256
`27d68088e0d467b7c1f2a3349dab10608198415d88ef086192c7b56169a1bc9a`) and the tools locked in `devkit.lock`.
The next commit adds these results, the day of the release and one correction of the README, and changes nothing else.

- **Status: PASS** (G1, G4 and G5)

**Standards:** Specification 4.12.0; ARFA 1.3 level 1; ASVS 5.0 level 2 (`composer.json`, `extra.kariricode`).

G6, the security gate of §24, is decided from the receipt of the exact commit of the release (§24.7), so its
result cannot be in this file: the GitHub release publishes the receipt and the SHA-256 of its `SHA256SUMS`.

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Static analysis | `composer phpstan` | level max, no error, no baseline | no error | pass |
| Code style | `composer cs-check` | no file to fix (`@PER-CS3x0`) | no file to fix | pass |
| Complexity | `composer complexity` | budgets of §13, cognitive complexity included | 250 methods within the budgets, 0 accepted | pass |
| Algorithmic cost | `composer perf-audit` | no finding outside the baseline (§13.3) | 65 files, 0 findings, 0 accepted | pass |
| Instruction counts | `composer perf-cachegrind` | each lane within 1% of its baseline (§13.4) | bounded-chat: 12,861,638 opcache (-0.01%), 9,763,731 jit (+0.94%) instructions per steady pass | pass |
| Unit tests | `composer test` | every suite passes; no failure, warning, deprecation or risky test | 1,932 tests, 12,064 assertions | pass |
| Coverage | `kcode test --coverage` | §19.5: 90% of the domain, 80% overall | lines: 99.10% (770 of 777), domain 98.98% (290 of 293); branches: 96.88% (837 of 864); counted on a copy of `src/` in which the 10 unqualified calls of functions such as `substr()` have a leading backslash, because PHP 8.4 compiles each of them to two paths and the second one, a function of that name in the namespace, does not exist (a lower bound: 2 tests that Xdebug cannot follow in a useful time left out of the branch count) | pass |
| Mutation | `composer mutation` | MSI and covered-code MSI at least 80% (§19.4) | covered-code MSI 99%, 1,078 mutants, 5 not detected | pass |
| Conformance | `composer test-conformance` | the rules of §29.2 pass | 32 tests, 2,630 assertions, part of the suite above | pass |
| Type coverage | `composer psalm` | error level 1, no error, no baseline | no error | pass |
| Security | `composer security` | no advisory, no secret, the fail-closed suite passes (§24) | no advisory in the project and toolchain locks, 0 secrets, 321 fail-closed tests | pass |
| Specification | `kcode spec:check` | nothing failed | 7 checks passed, 1 warning | pass |
| Examples (§17.3) | `kcode docs:examples:run` | every example that is not illustrative runs | 69 run, 2 illustrative | pass |

The one warning of `kcode spec:check` says that DevKit 1.15.0 checks against Specification 4.11.0. Neither 4.11.1 nor
4.12.0 changed a check of that command.

## Reproduction

[CI run 52842959843](https://github.com/KaririCode-PHP/ai-platform/actions/runs/52842959843) ran every check above except coverage,
which CI does not repeat. Coverage ran on the same revision in a container without network, with PCOV for lines and Xdebug for branches, PHP 8.4.27: `kcode test --coverage`, and PHPUnit with `--path-coverage`. Xdebug 3.4.5 had one correction there, a bounds check that it lacks when a generator resumes and without which it can end the process.

## Not automated

An independent reviewer decided these gates on 2026-12-30, on revision
`762987816a802d20c0cf91132ce6330a88795d05`. The reviewer is an AI agent (Claude) that wrote
one patch of 36 lines in `src/` with its tests, and the wording of the corrections it asked for, and none of
the other changes. Another such agent had reviewed the library in depth before.

| Gate | Decision | What it rests on |
|---|---|---|
| G2, the content: C1–C5 of §17.1, the README rules of §17.2, and whether each document serves its kind (§17.6) | Accepted | Every document was read as a newcomer reads it. The package was installed with Composer as the README says, from local archives of the released packages, in a new project and in one that had kariricode/contract 3.0. The first example of the README, "Ask a real model" against a local server, and all examples of both guides ran as printed; docs:lint, docs:verify and docs:examples:run pass (69 examples run, 2 are illustrative). The limits, the error table, the supply chain and the compatibility section agree with the code, and all 140 relative links lead to a file. |
| G3: a manual review for P0 issues | Accepted, no P0 | No P0 and no P1. The way by which one response could end the process is closed: more than 10,000 lists, objects and members are refused before anything is decoded. All of src was read again and attacked with a memory_limit of 128 MB, and nothing ended the process: a response took at most 4.3 MB and 2.3 s, its headers and chunks at most 11.3 MB and 1.5 s, and a stored row or a receipt no more than its own size. An answer can take about 110 times its bytes, so the application limits it with maxBytes, as the documents say. No wrong answer passed a gate, no money was spent or freed without evidence, no reservation was served twice, and the key was in no message, dump or trace. |
| G4: the declared levels have evidence | Accepted | composer.json, README, SECURITY.md and KC-AI-010 all say ARFA 1.3 level 1 and ASVS 5.0 level 2, and the ARFA table fits section 4 of the specification. All 76 tests that SECURITY.md names exist, and its map has a place for each of the 253 requirements of levels 1 and 2. In 17 of its rows 68 controls were broken one at a time, and a test that the document names failed for each of them. The row about time, memory and money is true now: it names the limit of a response and the test for it. |

The decision covers the commits after that revision as well: they add one correction of the README in the reviewer's
own words, this record and the day of the release, and change nothing else.

The review before this one had rejected G3 and G4: a provider could end the PHP process with one response inside the limit of
size. The library now refuses a response with more than 10,000 lists, objects and members before it decodes anything. The
reviewer wrote that patch, 36 lines with their tests, and the agent that prepared the release read and tested it. The other
corrections of that review are made too.

One question is the maintainer's: ADR-001 is still a proposal. No document of this repository builds on it.

Tried on this revision with a memory limit of 128 MB, and nothing ended the process: responses of up to 2 MiB in 40 forms;
13,398 random documents with exactly 10,000 or 10,001 parts, none judged wrong; 20 hostile answers over HTTP; stored rows and
receipts of 20 MB; and 4,000 governed calls in one worker, which stayed at 2.1 MB. An answer can take about 110 times its
bytes. An application limits that with `maxBytes`, and the documents say what a larger limit costs.

Held in the review before, whose code differs only in the patch: 120,000 random answers against a reader in another language;
58 ways of a server to misbehave, with one request each; a wrong, an expired and an unknown certificate, which never saw the
key; 210,000 random steps of an account against a model; two workers with one reservation, killed 60 times, with 3,560 calls
and none twice; and about 90 changed receipts, none confirmed.

`kariricode/database` 5.2.0 and `kariricode/service-client` 6.1.0 still require Contract 2.x. An application that uses one of
them gets a 2.x version of it today, although this library works with 3.0 as well.

The review ran on PHP 8.4 with SQLite. It did not cover PostgreSQL, MySQL, MariaDB and PHP 8.5, which the CI run above covers,
nor PHP-FPM, a 32-bit PHP or a real provider. It took static analysis, the coverage, the mutation score and the instruction
counts from the results above.
