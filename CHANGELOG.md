# Changelog

Every release and what changed in it, for the people who use the library. Versions follow
[Semantic Versioning](https://semver.org/). Before 1.0.0 a minor release can change a public type, and its section says
how to upgrade.

## [0.1.0] - 2026-12-30

The first release.

### Added

- Answers with a type. `BoundedChatModel` asks a language model for a structured answer and checks it in four steps: its
  identity and size, the outcome that the provider states, strict JSON with a closed schema, and a rule of your own
  (`SemanticRule`). An answer that fails one of them never becomes a value.
- A description of the answer that you expect, with texts, whole numbers and objects inside of objects (`ObjectSchema`,
  `StringSchema`, `IntegerSchema`). Nothing is converted: `"3"` and `3.0` are not the integer `3`.
- A provider for models that answer in the Chat Completions format, on your computer or at a remote service
  (`ChatCompletionsProvider`). One call is one request with a limit on the output and a timeout.
  `ChatCompletionsEndpoint` holds the address and the key, does not send a key over plain HTTP to another computer, and
  never shows it. Both need `kariricode/service-client`, which is optional. A `ChatProvider` of your own connects any
  other model.
- A limit on the cost. `GovernedInferenceExecutor` reserves the most that a call may cost, makes the call, and gives the
  answer out when its cost is confirmed. Until then you hold a `WithheldAnswer`, and asking again does not call the
  model again.
- One reservation is good for one question, and a question has one open attempt at a time. So a message that a queue
  delivers twice is not paid twice, as long as both deliveries take the same reservation id.
- An account for each tenant in PostgreSQL, MySQL, MariaDB or SQLite, in millionths of a currency unit, with the tables
  (`BudgetStore`, `DatabaseBudgetStore`). `unresolved()` finds the calls whose cost is still open, also those of a
  process that died. It needs `kariricode/database`, which is optional.
- An authority that says what a call really cost (`ChargeAuthority`). It can be yours, or `DatabaseChargeAuthority`,
  which reads charges that your billing process signed with Ed25519. That one needs ext-sodium.
- An event after each governed call, for your log and your metrics: which reservation, how it ended, what it cost and how
  long it took, and no text (`GovernedCallFinished`). You pass a closure as the last argument of the executor.
- Failures with a fixed text and a code from `AIP_5700` to `AIP_5717`. They never hold the prompt or the answer. When
  the database failed, what it said is the previous exception, for your log only.

[ADR-007](docs/adr/ADR-007-scope-of-the-first-release.md) says what is not part of it: embeddings, streaming, tool calls
through the protocol of a provider, and traces, metrics or logs that the library writes itself.
