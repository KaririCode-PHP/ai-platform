# ADR-009: Promise no stable type in 0.1, and make public what an application uses

- Status: Proposed. The maintainer confirms it with the first release
- Date: 2026-12-29

## Context

A version number promises nothing until each type says whether it belongs to the public API (Specification, section
32.3). Two things were wrong with what the types said:

- An application could not use the budget without internal types. It has to build a `Reservation`, its charge authority
  has to return a `BudgetEntry`, and the store and the authority for a database were internal as a whole.
- The types around `BoundedChatModel` were marked as stable, and the README called everything experimental. A stable
  type cannot change before the next major version. These ones will have to.

## Decision

1. **Every type that an application builds, implements, receives or catches is `@experimental`.** It is documented. A
   minor version may change it, and the changelog says how to upgrade.
2. **Everything else is `@internal`** and can change in any version. These are eight classes: the decision about one
   account, the rule for names, the reader of an answer, the writer of a JSON Schema, the reader of stored rows, and
   three parts behind the provider.
3. **No public signature names an internal type.** An application and its static analysis never need one.
4. **Three members of public types are internal.** `WithheldAnswer` has its constructor and `confirmedBy()`, and
   `GovernedResult` has `accounted()`. They decide whether an answer comes out before its cost is confirmed, and that is
   the work of the executor.
5. **No type is `@api` yet.** A stable signature may name only stable types, so one promise needs many others:

   | Types | What has to settle first |
   |---|---|
   | `ObjectSchema`, `StringSchema`, `IntegerSchema`, `StructuredValue` | An answer has no list, no decimal number, no boolean and no choice of words. Each of them widens what a field can hold |
   | `ChatRequest` | It has one prompt. A conversation has several turns |
   | `ChatModel`, `ChatProvider`, `SemanticRule`, `ProviderResponse`, `ChatResult` | They take or return the types above |
   | `ChatCompletionsProvider`, `ChatCompletionsEndpoint`, `OutputLimit` | They have been tried with one server. Others may need more than a name for the output limit |
   | `GovernedInferenceExecutor`, `BudgetStore`, `ChargeAuthority` and the values of the budget | Nobody has settled the bill of a remote provider with them yet |

`ApiSurfaceTest` holds the decision: it has the list of the internal types and members, and it reads every signature. A
change of what a version promises is a change of that test too.

## Consequences

- `composer require` writes `^0.1.0`, which takes no 0.2.0. An application moves to it when it has read the changelog.
- The numbers of `PlatformCode` keep their meaning in every version. A number is not used again.
- The texts of exceptions, the order of the fields in a request to a provider, and the speed are no part of any promise.
- A type becomes stable in a decision of its own.

## Alternatives Considered

- **Mark the chat boundary as stable.** Rejected: a list in an answer is the first thing that an application will ask
  for, and it would need a new major version.
- **Leave the types of the budget internal and describe them.** Rejected: Psalm reports each use of an internal type,
  and a reader cannot tell what may disappear.

## References

- KaririCode Specification 4.11.0, section 32.3.
- [ADR-006](ADR-006-governed-inference-execution.md): why an answer is withheld.
- [ADR-007](ADR-007-scope-of-the-first-release.md): what 0.1.0 holds.
