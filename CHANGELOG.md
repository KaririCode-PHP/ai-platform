# Changelog

Every release and what changed in it. Versions follow [Semantic Versioning](https://semver.org/). Before 1.0.0 a minor
release can change a public type, and its section says how to upgrade.

## [0.1.0] - unreleased

The first release.

### Added

- `BoundedChatModel` asks a language model for a structured answer and checks it in four steps: its identity and
  size, the outcome that the provider states, strict JSON with a closed schema, and a rule of your own. An answer that
  fails one of them never becomes a value.
- `ChatCompletionsProvider` reaches a model that answers in the Chat Completions format, on your computer or far away.
  One call is one request with a limit on the output and a timeout. `ChatCompletionsEndpoint` holds the address and the
  key, refuses to send a key over plain HTTP to another computer, and never shows it. They need
  `kariricode/service-client`, which is optional. You can also write a `ChatProvider` of your own.
- `ObjectSchema`, `StringSchema` and `IntegerSchema` describe the answer that you expect. Nothing is converted: `"3"`
  and `3.0` are not the integer `3`.
- `GovernedInferenceExecutor` puts a limit on the cost. It reserves the most that a call may cost, makes the call, and
  gives the answer out when its cost is confirmed. Until then you hold a `WithheldAnswer`, and asking again does not
  call the model again.
- One reservation is good for one request, and one question has one open attempt at a time. So a message that a queue
  delivers twice is not paid twice.
- `BudgetStore` keeps the account of a tenant in millionths of a currency unit. The library has an implementation for
  PostgreSQL, MySQL, MariaDB and SQLite, with the tables. It needs `kariricode/database`, which is optional. Its method
  `unresolved()` finds the calls whose cost is still open, also those of a process that died.
- A name of another form and an amount that is no integer are refused at once, and the exception says which one it is.
- `ChargeAuthority` says what a call really cost. The library has an implementation that reads charges which your
  billing process signed with Ed25519. It needs ext-sodium.
- An exception has a fixed text and a code from `AIP_5700` to `AIP_5799`. It never holds the prompt or the answer. When
  the database failed, what it said is the previous exception, for your log only.

[ADR-007](docs/adr/ADR-007-scope-of-the-first-release.md) says what is not part of it: embeddings, streaming, tool calls
through the protocol of a provider, and telemetry.
