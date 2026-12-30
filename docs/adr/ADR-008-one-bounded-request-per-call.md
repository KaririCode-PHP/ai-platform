# ADR-008: Ask a model with one bounded request

- Status: Accepted (maintainer decision, 2026-12-30)
- Date: 2026-12-29

## Context

`BoundedChatModel` checks what a `ChatProvider` brings back. It cannot see how the provider got it. Between the two
are questions that decide about money and about secrets: how often a request is sent, what ends a call, what counts
as an answer, and where the key of the provider can turn up.

`POST /v1/chat/completions` is the format that most remote services and most servers for local models answer. They do
not agree on every detail of it. `max_tokens` is the older name of the output limit, and some newer models refuse it.
Its newer name is `max_completion_tokens`, and some servers ignore it. Ollama 0.24.0 does: asked for at most 5 tokens
under the newer name, it wrote 201 and said nothing (tried on 2026-12-29).

## Decision

`ChatCompletionsProvider` sends the request through `kariricode/service-client`. It is in
`src/Integration/ServiceClient/`, beside the adapter for the database, because the package works without it.

1. **One call is one request.** The provider repeats nothing and follows no redirect. When the client says that it
   has sent the request more than once, the answer is not used, whatever it says.
2. **The output limit and the timeout are always set.** Without the first a ceiling would be a guess. The application
   chooses the name of the limit with `OutputLimit`. When a server reports more output tokens than it was allowed,
   the answer is not used, because the ceiling does not hold there.
3. **The request says no more than it must:** the model, the system text, the prompt, the limit and the schema of the
   answer. The schema goes out with its fields and their types, in the order in which the application wrote them. The
   length of a text and the range of a number stay here: servers know different parts of JSON Schema, a strict one
   refuses the whole request for a part that it does not know, and the answer is checked here in any case.
4. **An answer is used when it is whole.** Its body has at most 2 MiB and at most 10,000 lists, objects and
   members, and both are checked before it is decoded. It is strict JSON with one answer in it, and it says how that answer ended. Everything else has a name:

   | What comes back | What the application gets |
   |---|---|
   | `finish_reason` is `stop`, with a text | the text goes to the next gate |
   | `finish_reason` is `length` | `Incomplete` |
   | `finish_reason` is `content_filter`, or the message has a `refusal` | `Refused` |
   | Another `finish_reason` or none, two answers, no text, another format, a body that breaks off or is too long, more than one request | `UnusableCompletionException` |
   | A redirect; a status that refuses the key, the address, the model or the request | `ProviderRefusedException`. Somebody has to change the set-up |
   | Status 408, 425, 429 or 500 and above; no connection | `ProviderUnavailableException`. Later it may work |
   | Nothing within the timeout | `ProviderTimeoutException` |
   | A client that does not know the service | `InvalidProviderSetupException` |

5. **The key belongs to the client.** `ChatCompletionsEndpoint` holds a URL and a key, and makes a client from them that
   repeats nothing. It refuses a key that would go over plain HTTP to another computer, and shows the key to nobody.
6. **Nobody repeats what the server said.** An exception has a fixed sentence and the number of the status. The text
   of an error can quote the prompt. The exceptions of the client are not passed on either, because PHP keeps the
   arguments of every call in them, and one argument is the request with the key and the prompt. For a connection that
   failed, a new exception carries the reason that the network gave.

## Consequences

- Every failure after the reservation leaves the ceiling held, also a refused key. The library cannot know what a
  server puts on its bill.
- The timeout limits each wait for data, not the whole call. A server that writes nothing until its answer is ready
  has to be ready in that time. One that sends a byte now and then can take longer.
- An application can bring a client of its own, for example with tracing. It then answers for the key and for the
  number of requests itself. Point 1 still holds.
- Temperature, seed and other settings of a model cannot be sent. An application that needs them writes a
  `ChatProvider`.

## Alternatives Considered

- **Repeat a request that failed.** Rejected: the first one may have cost money, and only the application knows
  whether a second one is worth it.
- **Send the limits of the fields too.** Rejected: see point 3. A model that should know them can read them in the
  system text.
- **Take the key in the constructor of the provider.** Rejected: the client opens the connection and knows its
  address, so it is the place that can refuse to send a key.
- **Keep the exception of the client as the previous one.** Rejected: whoever sends exceptions to another system would
  send the key with them.
- **Send both names of the output limit.** Rejected: a server may refuse a request that has both.

## References

- [KC-AI-010](../spec/KC-AI-010.md), R07, R08, R12 and R13.
- [ADR-002](ADR-002-shared-mechanism-owners.md): `kariricode/service-client` owns the transport.
- [ADR-006](ADR-006-governed-inference-execution.md): what a failed call does to the account.
- [ADR-007](ADR-007-scope-of-the-first-release.md): one provider and no code for a single vendor.
- RFC 6750, section 2.1: the form of a Bearer token.
