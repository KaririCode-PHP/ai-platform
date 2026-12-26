# Local draft validation

Date: 2026-12-22. Scope: the draft repository files, before the initial pull
request. Not a quality-admission record or runtime release attestation.

- PHP CLI 8.4.28 and official published DevKit 1.11.0 PHAR verified against
  SHA-256 `82047183eab9347d7a4f982b4caa67a4221c275b5a44e360f3b6154638729dcd`.
- `kcode --no-docker docs:lint`: no issues.
- `kcode --no-docker secret:scan`: zero findings (the scanner's scope is
  credential patterns, not full ASVS verification).
- Composer 2.11.4 `validate --strict`: passed; `audit --locked --abandoned=fail`:
  no packages to audit. The lock has no production or dev PHP dependencies.
- 3 schema definitions, positive examples, 35 fixture cases and 2 strict parser counterexamples passed; JSON Schema validator 4.26.0.
- Local relative Markdown links, JSON parsing and workflow YAML parsing passed.

At this historical checkpoint, the draft verification workflow ran on PHP
8.4 and 8.5. No runtime code or release existed at that checkpoint. Current
development status is recorded in the [admission plan](ADMISSION.md).
PHPUnit, PHPStan, Psalm, CS-Fixer, mutation, benchmark, full security scan,
Specification admission, independent ARFA and ASVS evidence remain NOT_RUN.
No levels are declared. See [admission plan](ADMISSION.md).

## Exact numeric fixture regression (2026-12-25)

The draft parser preserves decimal precision before JSON Schema validation.
Fractional values rounded to integers by binary floating-point are rejected;
non-finite numeric input is rejected, and mathematically integral decimal and
exponent tokens remain compatible with Draft 2020-12. These checks exercise
synthetic fixtures only, not the production serialization or runtime admission.

## Malformed Unicode fixture regression (2026-12-25)

The independent draft fixture oracle enforces valid Unicode scalar values
before schema validation. RFC 8259 §8.2 describes the interoperability risks
of escaped unpaired surrogates; RFC 8785 §3.2.2.2 requires canonicalization to
terminate on invalid Unicode. See [RFC 8259](https://www.rfc-editor.org/rfc/rfc8259.html#section-8.2)
and [RFC 8785](https://www.rfc-editor.org/rfc/rfc8785.html#section-3.2.2.2).

At baseline `ae4b5145c87cfad0b2d05df6aa5eaf79792faeb0`, 28 malformed controls
were accepted. The regression suite rejects the same 28 controls
covering root strings, object keys, nested values, arrays and schema string
fields, and preserves three valid supplementary-character controls. Run
`python tools/validate-schemas.py` with the repository's pinned fixture dependencies.

Traceability: `KC-AI-010-R08` / `PLATFORM-NEG-08-UNICODE`.
This is synthetic fixture evidence only. The KaririCode Serializer remains
the production strict JSON mechanism. This oracle does not establish runtime behavior or release admission.
