# Entry gate of slice P1

Date: 2026-12-25. Status: **ACCEPTED — package configuration prepared, runtime evidence NOT_RUN**.
Maintainer accepted ADR-004 and the named consumer on 2026-12-24 (America/Recife).
Reviewed AI Platform main: `e586a15bdffea0a6d5b5a3339b249dd22ea61ca6`.
This is an entry-gate review, not a runtime or release admission.

| Item (blueprint §12.1) | Disposition |
| --- | --- |
| 1. Named consumer | Accepted: a new Examples model-response-validation lab, independent of the existing books HTTP/MCP lab |
| 2. Current reuse review | Reviewed below; new types are proposals, not API |
| 3. Accepted ADR | [ADR-004](../adr/ADR-004-p1-bounded-chat.md) accepted by the maintainer |
| 4. Required decisions | D-02, D-06, D-07, D-10 and D-11 have accepted records; D-05 remains P4 |
| 5. Exception block | Claimed: AIP 5700–5799, exception main `4af2cad`; signed 2.2.2 precedes this registry update |
| 6. Package files | Library manifest, locks and root configurations present; calibrated below; actual runtime gates NOT_RUN |
| 7. Threat model | Planned controls in [SECURITY.md](../../SECURITY.md#p1-threat-model); no runtime evidence |

## Revisions and release identity

The following annotated tag objects were retrieved from their official repositories.
GitHub's tag verification endpoint returned `verified: true`, `reason: valid`,
and the commit listed below on 2026-12-25. This is tag identity evidence, not
proof of full runtime compatibility or release admission.

| Component | Signed release | Commit |
| --- | --- | --- |
| Specification | 4.9.0 | `d65c082fabee0f950452ce92a07cff472a04cc9e` |
| Contract | 2.17.2 | `4a3263ef4f2353ec5f5e23020032aa49c144fd51` |
| Exception | 2.2.2 | `968966f8e5256bf7da01eb15bcd453126c6d57b2` |
| Serializer | 3.3.0 | `0e0b60c4c934fe565af17bbe3b0ccec122b3ac6b` |
| Service Client | 5.1.1 | `e08fdf7fb9e5ee293a27ed136a0e0a5e50654de9` |

Documentation main `d1928f87d1ef006e5188e9ed94ff18c805f9eefc`;
Examples main `57a2150fabf5e11a74e46d3e1f3db6f91f9ee1b1`;
MCP main `34290d9101a16ad9e61cd44c7bcb24662feb2185`.

DevKit 1.12.1, PHAR SHA-256
`e7c564952a0228fef8ac0a44e822c047ee2dce76ae76c5fa28a7df16475c42b2`
is the admitted engineering tool examined in this cycle. Recheck its checksum,
signed release and CI provenance before use. The Spec 4.9.0 source remains
normative; the PHAR bundles the older 4.8.1 checker.

## Reuse review

| Need | Existing owner | Finding and P1 consequence |
| --- | --- | --- |
| Model chat capability | Contract 2.17.2 has no AI/model port | Propose ChatModel only in AI Platform; no speculative EmbeddingModel implementation before P5 |
| Validation outcome | Contract Result/ValidationResult | Reuse where expected validation failure fits; the generic Validator does not promise strict closed schema semantics |
| Fault taxonomy | Contract Exception; Exception 2.2.2 | Use official families; registry claim is on exception main. No new family or arbitrary message |
| Parse JSON | Serializer 3.3.0 StrictJsonReader | Refuses duplicates and out-of-range cases; returns native int/float distinctly, rejects malformed input. Native integer gate must not cast a float |
| Canonical digest | Serializer 3.3.0 CanonicalJson | Same owner; canonicalization is not type validation and cannot recover original fractional lexemes |
| Schema and typed decode | MCP ToolType, Shape and Integration/OpenApi | Tool-specific implementation; ADR-004 MCP permits binary-double integer equivalence that P1's native integer rule cannot reuse unchanged. Do not import MCP or copy its decoder |
| Provider transport | Service Client 5.1.1 SseTransport | Sends GET; model streaming POST still outside P1. Adapter spike and owner change remain P4 under ADR-002 |
| Tenant/identity | Contract Security/Identity, Context/ContextStorage | Authority remains host-owned. No model result is a grant. P1 synthetic classification does not dispatch a tool |
| Capability/request/result values | No matching port/value in Contract | Immutable closed values for this use only; public API and naming remain subject to accepted ADR and conformance tests |

The source of the exception code block is the [registry](https://github.com/KaririCode-PHP/exception/blob/4af2cad190566ca6bbdbc2de50b678b0df350af8/CODE-BLOCKS.md).
The official [book lab](https://github.com/KaririCode-PHP/examples/tree/57a2150fabf5e11a74e46d3e1f3db6f91f9ee1b1/labs/books-http-mcp)
already checks authorization and idempotency. The accepted new lab will consume
chat results without calling or modifying it; a later separate slice must
demonstrate any interaction with the existing authorized tool boundary.

## Source probe (not runtime acceptance)

A read-only probe of the released Serializer reader on PHP 8.4.29 and 8.5.14
produced identical types and refusals:

| Raw input | Reader |
| --- | --- |
| 15 | int 15 |
| 15.0 / 15e0 | float 15.0 |
| 15.0000000000000001 | float 15.0 |
| numeric string 15 | string |
| equal keys expressed with a Unicode escape | MalformedPayloadException |
| 1e400 / 1e-400 / 9223372036854775808 | MalformedPayloadException |

The three float cases must all fail a native integer field at gate 3. The
existing schema fixture instead accepts exactly integral decimal values;
it must continue to reject fractional ones with its exact decimal oracle.
Neither test should be weakened to match the other.

## Disposable package configuration calibration

The proposed library manifest resolved Contract 2.17.2, Exception 2.2.2 and
Serializer 3.3.0 without scripts or plugins. The generated lock references
the same signed commits as the release table. The DevKit configuration and
lock come from the current MCP package, with the blueprint §11.3 tool pins.
The manifest, lock and root configuration candidate were tested in a
disposable directory with one synthetic boundary class and one test.
No runtime code was added to this repository.

On PHP 8.4.29, DevKit 1.12.1 successfully provisioned 113 toolchain packages.
Style, PHPStan max, Psalm 1, complexity, algorithmic cost, PHPUnit with
coverage (1 test, 2 assertions), mutation (3 of 3 killed), strict Composer
validation, both lock audits (zero known advisories), documentation
lint/reference checks, secret self-test and scan, and SBOM generation passed. On PHP 8.5.14, the same disposable
configuration passed analysis, unit tests and style.
Psalm initially could not create its cache in the read-only home directory;
setting a writable XDG cache directory resolved it without changing the
analysis configuration. The artificial probe is tooling calibration, not a
measurement of P1.

The Spec check reported only the two undeclared levels and the known
4.9.0/4.8.1 checker warning. Owner-controlled security scanning, runtime
conformance, independent review and actual package admission remain pending.
The calibrated root files are committed; no synthetic class or test was
committed. On the runtime branch, repeat the applicable gates against its exact locks
and actual implementation, including PHP 8.5 and all required evidence.

## Planned acceptance oracles

Runtime slice under construction. The schema gate and local bounded-chat pipeline have tests; see
[P1 pipeline review](P1-CHAT-PIPELINE.md). The named consumer, independent
security review, measurements and exact candidate admission remain NOT_RUN.

| ID | Requirement | Acceptance |
| --- | --- | --- |
| P1-C01 | R01 / T01 (chat only) | Named consumer calls the proposed ChatModel on a fake provider; no network/effect |
| P1-C02 | R02 / T02 | Unsupported capabilities are refused; provider call counter remains zero |
| P1-C03 | R03 / T03 | Mutating caller input cannot change request or result; nested values are immutable |
| P1-C04 | R05 / T05 | Missing, extra, invalid nested fields or unsupported schema cannot yield a success |
| P1-C05 | R08 / T08 | Every gate runs in order; a failure prevents every subsequent gate and result exposure |
| P1-C06 | R08 / NEG-08 | Duplicate and escaped-equivalent keys, numeric string, bool, fractional/decimal/exponent integer tokens, overflow, malformed input refused |
| P1-C07 | R05 / R08 | Independent pinned schema oracle plus explicit native integer restriction agrees over positive/negative boundary cases; deliberate mutations must fail |
| P1-C08 | R02 / R08 | An untrusted answer claiming another authority or a tool call cannot execute an effect; no raw prompt/output in diagnostics |
| P1-C09 | §29 / §32 | Pinned package locks, PHP 8.4/8.5, all applicable DevKit gates and candidate-bound evidence; no ARFA/ASVS declaration without acceptance |

R01 embedding is P5, R06/R09/R10 are P2, R04/R11/R12 are P3,
and R07 is P4. No partial P1 result is a release candidate. Runtime request-path performance
lanes must be measured under Spec §13.4 before admission.

## Next step

The maintainer has accepted ADR-004 and the named consumer. The library
package files were resolved with the pinned toolchain. The schema gate is now developed test-first. See [P1 schema gate](P1-SCHEMA-GATE.md) for scope.
The ordered pipeline has local tests. Complete the named consumer next. The independent security policy is
still owned by the maintainer under ADR-003. Do not publish a runtime, declare
levels, or admit a release with missing evidence.
