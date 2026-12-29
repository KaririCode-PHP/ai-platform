# ADR-007: Release the chat boundary with one provider, and leave the rest out

- Status: Proposed. The maintainer confirms it with the first release
- Date: 2026-12-29

## Context

Nothing of this package was released before 0.1.0. The branch had grown in several directions at once: a chat
boundary, a budget store, two parsers for streams, buffers for tool arguments, and drafts for embeddings and
telemetry. Only the chat boundary and the budget store had a caller. No `ChatProvider` could open a stream, and no
class called a tool buffer.

A public type that nobody calls still has to be kept compatible, reviewed and secured. The stream parsers followed
the formats of two vendors, and the rule of the ecosystem is no code for a single vendor.

Most remote services and most servers for local models (llama.cpp, Ollama, vLLM) answer the same request format,
`POST /v1/chat/completions`.

## Decision

1. **0.1.0 holds five parts:** the chat boundary with its four gates, one provider for the Chat Completions format,
   the governed execution, the budget store and the signed charges.
2. **One provider serves remote and local models.** It is configured with a URL and a model name. A vendor gets no
   class of its own.
3. **Four things are left out:** embeddings, streaming, tool calls through the provider's protocol, and telemetry of
   its own. The executor tells a listener how each call ended, and the application writes it down.
   A model proposes a tool call as a structured answer. `kariricode/ai-agent` authorizes the proposal and
   `kariricode/mcp` runs the tool.
4. **The code without a caller leaves the tree.** It stays in the history, at commit
   [`a228d91`][last-commit]. Whoever needs a stream starts there:

   | What | Where, at that commit |
   |---|---|
   | Text stream of the Chat Completions format | [`src/Integration/ChatCompletions/TextStream.php`][stream-openai] |
   | Text stream of the Anthropic Messages format | [`src/Integration/AnthropicMessages/`][stream-anthropic] |
   | Buffers for tool arguments, stream budget, usage at the end of a stream | [`src/Streaming/`][streaming] |
   | Loopback proof over Service Client | [its scripts][loopback] and [its record][loopback-record] |
   | Arithmetic of the budget, written a second time in Python | [`tools/check-budget-ledger.py`][ledger] |
   | Drafts of JSON records for budgets, usage and engineering evidence | [`schemas/`][schemas], [`tools/validate-schemas.py`][schema-check] |
   | Conformance blueprint, and the quality records of that time | [`docs/how-to/conformance-blueprint.md`][blueprint], [`docs/quality/`][records] |

## Consequences

- The public surface is small enough to review type by type.
- An application waits for the whole answer. A long answer needs a generous timeout, and the reader sees nothing
  until it is complete.
- The numbers KC-AI-010-R04 and R11 stay reserved, so a later version can take the requirements up again as they
  are.
- A stream parser that comes back needs a `ChatProvider` that opens the stream. The code at `a228d91` does not have
  one.
- A model that only speaks another format needs an adapter of the application, behind `ChatProvider`.

## Alternatives Considered

- **Release everything as experimental.** Rejected: the parsers and buffers would be public types without a caller,
  and every change to them would be a change of the package.
- **Keep the code in the tree as internal.** Rejected: code that no path reaches still costs analysis, mutation
  testing and review, and a reader takes it for a feature.
- **One adapter per vendor.** Rejected: the formats of the vendors change on their own schedule, and one common
  format already reaches remote and local models.
- **A package of its own for streaming.** Postponed: there is no consumer that would show what it needs.

## References

- [KC-AI-010](../spec/KC-AI-010.md) and [KC-AI-009](../spec/KC-AI-009.md).
- [ADR-002](ADR-002-shared-mechanism-owners.md): `kariricode/service-client` owns the transport.
- [ADR-004](ADR-004-p1-bounded-chat.md): the chat boundary, without a provider that reaches a network.

[last-commit]: https://github.com/KaririCode-PHP/ai-platform/tree/a228d911f50c4d32d601aa338b13582185539b58
[stream-openai]: https://github.com/KaririCode-PHP/ai-platform/blob/a228d911f50c4d32d601aa338b13582185539b58/src/Integration/ChatCompletions/TextStream.php
[stream-anthropic]: https://github.com/KaririCode-PHP/ai-platform/tree/a228d911f50c4d32d601aa338b13582185539b58/src/Integration/AnthropicMessages
[streaming]: https://github.com/KaririCode-PHP/ai-platform/tree/a228d911f50c4d32d601aa338b13582185539b58/src/Streaming
[loopback]: https://github.com/KaririCode-PHP/ai-platform/tree/a228d911f50c4d32d601aa338b13582185539b58/tools/p4
[loopback-record]: https://github.com/KaririCode-PHP/ai-platform/blob/a228d911f50c4d32d601aa338b13582185539b58/docs/quality/P4-POST-COMPATIBILITY.md
[ledger]: https://github.com/KaririCode-PHP/ai-platform/blob/a228d911f50c4d32d601aa338b13582185539b58/tools/check-budget-ledger.py
[schemas]: https://github.com/KaririCode-PHP/ai-platform/tree/a228d911f50c4d32d601aa338b13582185539b58/schemas
[schema-check]: https://github.com/KaririCode-PHP/ai-platform/blob/a228d911f50c4d32d601aa338b13582185539b58/tools/validate-schemas.py
[blueprint]: https://github.com/KaririCode-PHP/ai-platform/blob/a228d911f50c4d32d601aa338b13582185539b58/docs/how-to/conformance-blueprint.md
[records]: https://github.com/KaririCode-PHP/ai-platform/tree/a228d911f50c4d32d601aa338b13582185539b58/docs/quality
