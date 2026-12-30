# Contributing to kariricode/ai-platform

## Setup

```bash
composer install     # the runtime, from composer.lock
kcode init           # the tools pinned in devkit.php, into .kcode/
```

[KaririCode DevKit](https://github.com/KaririCode-PHP/devkit) (`kcode`) installs the tools and runs them with the
configuration of this repository. Install the release that [`.github/workflows/ci.yml`](.github/workflows/ci.yml) pins
by version and SHA-256.

PHP needs the extensions openssl, pcntl, pdo_sqlite, posix and sodium for the suites, and pcov or Xdebug for the
mutation tests. No server is needed: the budget runs on SQLite, and the tests start the provider that they ask.

## Gates (KaririCode Specification 4.12.0 §29.1)

| Command | Passes when |
|---|---|
| `composer cs-check` | no file has to be fixed (PER Coding Style, `@PER-CS3x0`) |
| `composer phpstan` | level max with the strict rules on `src` and `tests`, no error, cognitive complexity up to 15 in a method |
| `composer psalm` | level 1 on `src`, no error |
| `composer complexity` | cyclomatic complexity up to 10, nesting up to 3, parameters up to 4, without an exception |
| `composer perf-audit` | no finding of the KC-PERF rules |
| `composer test` | every suite is green. Risky tests, warnings, notices and deprecations fail |
| `composer mutation` | at least 80% of the mutants are found, of all and of those that are covered |
| `composer docs-check` | the documents pass the linter, their links and their examples work |
| `composer check` | all of the above, in this order |
| `composer spec-check` | the package fits the specification: its manifest, its configuration and its documents |
| `composer security` | valid manifest, no advisory in both locks, no secret in the tree, the refusals are green |

CI runs them on PHP 8.4 and 8.5, and the suites once more with the lowest versions that `composer.json` allows. It does
not run `kcode security:scan`, which has the taint analysis and the code rules of Specification §24.2: run it before a
release. CI also runs four checks that need more than PHP and its tools:

| Command | Passes when | Needs |
|---|---|---|
| `php tools/prove-budget.php sqlite` | 4 and then 16 processes that compete for one account never exceed its limit, and a killed process loses nothing | a disk |
| `bash tools/ci/prove-budget-on.sh pgsql postgres:17-alpine` | the same on a server. It takes `mysql` and `mariadb` too | Docker on Linux |
| `composer fixtures-check` | a program without PHP gives each answer in `tests/fixtures/` the same verdict | Python 3 and the packages of `tools/requirements.txt` |
| `composer perf-cachegrind` | a chat takes at most 1% more instructions than `tools/quality/devkit-instructions.json` says | Valgrind, and the PHP version that the file names. With another one the result is "undecided" |

The numbers in that file belong to one build of PHP, the one that CI installs (from `shivammathur/php-ubuntu`). Another
build of the same version, such as the official Docker image, needs another number of instructions for the same work.
Take new numbers with the build of CI only.

When you connect a new provider, run `php tools/ask-a-model.php` against it. It asks a real model and may cost money, so
CI does not run it.

## Rules

- Begin with [KC-AI-010](docs/spec/KC-AI-010.md). A change of what the library promises changes the specification, its
  table `tests/traceability.csv` and the tests together. `TraceabilityTest` compares them.
- `src/Contract`, `src/Core`, `src/Enum` and `src/ValueObject` know no SQL and no HTTP. `kariricode/database` is used in
  `src/Integration/Database` only, and `kariricode/service-client` in `src/Integration/ServiceClient` only.
  `StructureTest` checks it.
- An answer becomes a value behind the four gates and nowhere else, and the gates keep their order.
  `ResponsePrecedenceTest` checks it.
- A cost is an integer in millionths of a currency unit. An unknown cost stays reserved: nothing makes it zero, and
  nothing repeats a call. No transaction is open while a model works.
- Every SQL statement is a constant and binds its values. `CodingRulesTest` reads every statement, and `BoundValuesTest`
  runs each of them.
- What can happen in a correct program is a value: a case of an enum, or `null`. An exception means that a value could
  not be made or a step could not be done.
- An exception has one final class for each failure, fixed sentences in named constructors and typed data. It never
  carries a prompt, an answer, a key or the words of a provider. `ExceptionShapeTest` checks the form.
- A type is `@experimental` or `@internal`. A public type says what it needs and what it does, and has an example that
  runs. `ApiSurfaceTest` checks it, and [ADR-009](docs/adr/ADR-009-no-stable-type-yet.md) says why nothing is stable
  yet.
- A value object does not write itself. `Core/ChargeReceiptJson` does it for a receipt.
- The time comes from a closure, and nothing is kept in a static property.
- A correction comes with a test that fails without it. The name of a test is a sentence that says what holds. A test of
  a refusal is in the group `fail-closed`.
- At most four parameters in a method, and names for the arguments from three on. No `*Interface`, `*Manager` or
  `*Helper`.
- Everything in this repository is in English. Commits follow Conventional Commits.

## Codes

`kariricode/exception` keeps 5700 to 5799 with the prefix `AIP` for this library. [The README](README.md#errors) lists
the ones in use, and `PlatformCode` holds them. A new failure takes the next number. A number is never used for
something else.

## Decisions

Decisions are in `docs/adr/` (context, decision, consequences, alternatives, references). An accepted record is not
edited. A later one replaces or refines it.
