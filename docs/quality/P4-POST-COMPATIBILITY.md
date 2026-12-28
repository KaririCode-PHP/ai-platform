# P4 POST stream compatibility experiment

ADR-002 assigns HTTP to Service Client. This development probe targets
[Service Client #16](https://github.com/KaririCode-PHP/service-client/pull/16)
at the historical `9fa756a687dcb6a3186aacaa152f999b44989ada` and `763d81a724d27f72c89debf6648a0a5f99d43d93` revisions. The current probe targets the owner-approved strict 6.0 candidate in [Service Client #17](https://github.com/KaririCode-PHP/service-client/pull/17), exact source `2ce6ed85162b1d9807b9fa8d1e1aece295e1eb46`. No Composer runtime dependency changes.

With AI Platform development dependencies installed, PHP 8.4 or 8.5 with PDO SQLite,
Python 3.12 and a trusted checkout of that exact Service Client revision,
run from the AI Platform repository root:

```sh
test "$(git -C ../service-client rev-parse HEAD)" = 2ce6ed85162b1d9807b9fa8d1e1aece295e1eb46 &&
python3 -O tools/p4/check.py php ../service-client
```

The runner starts a fresh IPv4 loopback server per case. PHP loads the
candidate source directly. Service Client owns HTTP, POST encoding, SSE parsing and the wire cap.
Serializer owns strict JSON decoding. Database owns the transaction.
The Python server supplies synthetic transcripts and counts requests only.
The synthetic dialect uses a call id, text
deltas, optional final usage and a DONE marker. The fixture verifies zero POSTs for local refusal and
one JSON POST per dispatched case. Raw bytes (512), event data bytes (256) and event
count (4) are separate limits. The idle timeout and observed event
deadline cannot interrupt a blocked process. The test runner provides
an outer process timeout.

## Stream policy and accounting evidence

The probe registers the Service Client stream logging, rate, authentication,
idle timeout, tracing and manual breaker policies. Contract implementations
are the candidate's test doubles. No production quota or breaker state is
used. Unary authentication and retry remain enabled as negative controls.
Each actual POST must carry the synthetic stream marker and a trace header,
without the unary marker. The receiver counts requests independently.
The PHP process checks trace continuity, the log field allowlist, the
permit outcome count and SQLite state.

| Scenario | POST count | Reservation |
| --- | ---: | --- |
| Local limiter or open circuit before the first dispatch | 0 | Released |
| Remote 401, 429 or 503 | 1 | Held unknown |
| Normal, missing or interrupted usage | 1 | Held unknown |
| Duplicate, malformed, uncorrelated, late or out-of-order data | 1 | Held unknown |
| Event, decoded byte or raw byte limit, or wrong media type | 1 | Held unknown |

The local 429 is a synthetic response from RateLimiterBridge with trusted
rate_limited metadata. Remote HTTP status alone never releases funds.
These rules depend on one attempt with a known interceptor order and
no earlier dispatch. Replaying the reservation never permits a second send.
A cancelled log can reflect a consumer stopping on a local refusal.
Only a complete transcript can emit authoritative counts.

18 cases passed locally on PHP 8.5.14 with a source-mapped Composer loader,
SQLite and normal and optimized Python. This exercise does not admit a
release, production credentials, provider-specific parsing, remote
cancellation, TLS, shared quota storage or monetary settlement.
See the [reuse review](AI-REUSE-REVIEW.md).

## Chat Completions text adapter

The original Chat Completions extension ran 24 additional cases (42 at that stage). The internal
adapter in `src/Integration/ChatCompletions/TextStream.php` builds the payload
for POST /v1/chat/completions and accepts normalized SSE message data.
The probe owns ServiceRequest and the candidate transport. The wire adapter
is isolated from the public ChatProvider interface until dependency
admission. See the [streaming event reference](https://developers.openai.com/api/reference/resources/chat/subresources/completions/streaming-events).

One instance consumes one text choice at index zero. Non-null audio deltas and
non-string refusal values are rejected; absent or null optional fields remain
valid. The [official SDK response model](https://github.com/openai/openai-python/blob/main/src/openai/types/chat/chat_completion_chunk.py)
separates text, audio and refusal values. This adapter does not support audio. The fixture checks
the outgoing message and both usage request profiles. Configure the profile
before sending. Never retry a billable POST to negotiate an option.
The first chunk establishes a stream ID and model label within the trusted
transport. Neither field authenticates the endpoint. The host owns model
authorization, prompt limits, reservation and output limits.

Only stop followed by DONE and clean exhaustion exposes assembled text.
Refusal, filtering, length exhaustion and missing DONE expose no text.
The transport log records generator exhaustion independently of model
completion. A final usage block already received before disconnect can
still provide token observations. Missing counts remain unknown. No token
report releases a charge. Multiple choices, tool calls, mismatched totals
and changes to the stream identity are rejected. A rejected provider sequence
permanently invalidates the original usage collector, even if it previously
received a valid final report. The durable hold is committed before usage
consumption; replacement collectors cannot mask rejection in the Chat
Completions loopback proof.

Local PHP 8.5.14 and Python normal and optimized runs used loopback HTTP
and synthetic responses only. No live inference, API credentials, TLS,
provider-specific extensions or production readiness are demonstrated.

## Provider validation scope

The host selects a model and whether to request usage before dispatch.
OpenAI, Ollama and LM Studio expose Chat Completions routes. Their actual
server versions and models require separate live validation. The local
profile omits stream_options. Both profiles require a single choice, stable
nonempty ID and model, chat.completion.chunk events, a recognized finish
reason and DONE. A server that combines usage with a choice is unsupported.
No credentials are needed for the 42 loopback cases. No runtime dependency
on an unreleased HTTP transport is introduced.

- [OpenAI stream events](https://developers.openai.com/api/reference/resources/chat/subresources/completions/streaming-events)
- [Ollama compatibility](https://docs.ollama.com/api/openai-compatibility)
- [LM Studio chat completions](https://lmstudio.ai/docs/developer/openai-compat/chat-completions)

## Anthropic Messages text adapter

The current common loopback harness includes 30 additional Anthropic
Messages cases, spanning named events, cumulative usage, refusal,
interruption, unsupported content, one-attempt dispatch and transport bounds.
See the [bounded profile and traceability](P4-ANTHROPIC-MESSAGES.md).
Neither provider is admitted for real dispatch.

## Strict Service Client 6.0 compatibility

The probe uses the retained TransportException catch marker but classifies
remote 401, 429 and 503 through StreamRejectedException, a verified wire
ceiling failure through ResponseTooLargeException, and framing failures
through TransportErrorException. No arbitrary code or unrelated transport
exception is converted to an admitted outcome. The existing default
rethrow and unknown usage handling remain unchanged.

Against previous strict source 82ab1c7f2926efef4a45aac28892e638357b6223,
72 loopback scenarios passed in each of normal and optimized Python on PHP
8.4.29 with actual SQLite (144 executions total). This evidence is scoped to
the probe and the exact source, not full admission of either package.

The current probe binds a 60-micro-unit invocation ceiling below the tenant
limit of 100. After a hold a second one-unit attempt must be denied. After
a proven local refusal the same attempt must be admitted and immediately
released without transport. Both paths preserve the expected tenant balance.
The local loopback checks target 2ce6ed85162b1d9807b9fa8d1e1aece295e1eb46.
This is a development checkout only. No live credentials or billable requests.
