# P4 Anthropic Messages development profile

Status: internal development evidence only. KC-AI-010-R07/T07, R04,
R08, R09, R11 and R12 and the P4 slice in the [blueprint](../how-to/conformance-blueprint.md)
remain subject to full acceptance. [ADR-002](../adr/ADR-002-shared-mechanism-owners.md)
assigns HTTP, SSE framing, TLS, resilience, credentials and transport
cancellation to Service Client. No second HTTP client, copied JSON decoder,
or production dependency on a development Service Client revision is added.

## Scope and primary references

The source describes the plain-text Messages streaming profile of API version
2026-10-21. The host supplies an exact approved model identity, version header,
prompt and positive output ceiling, and owns endpoint authentication and
authorization. The internal adapter accepts normalized named SSE events and uses
the existing StreamBudget, StreamUsage, strict Serializer reader and
ProviderResponse envelope. No provider type crosses a public port.

Current official documentation reviewed on 2026-12-26:

- [Messages API request](https://platform.claude.com/docs/en/api/messages/create)
  and [API version selection](https://platform.claude.com/docs/en/api/versioning):
  model and output ceiling are explicit; streaming uses a versioned request.
- [Streaming Messages](https://platform.claude.com/docs/en/build-with-claude/streaming):
  ordered message and indexed block events, cumulative usage, ping, and errors.
- [Stop reasons](https://platform.claude.com/docs/en/build-with-claude/handling-stop-reasons):
  completed, limited, refused and provider-directed continuation are distinct.
- [Prompt caching](https://platform.claude.com/docs/en/build-with-claude/prompt-caching):
  cached input classes have different usage semantics from uncached input.

The selected profile requests no cache controls, tools, thinking, citations,
resumable operations or provider fallback. It accepts only a single message,
ordered text blocks and a terminal message phase. Named events must match the
JSON type. Unknown, error, unsupported blocks, malformed usage, unexpected
model or explicit later identity and invalid transitions throw the established
typed failure, permanently invalidating the original usage collector. Unknown
events are conservatively rejected in this bounded profile rather than
interpret unrecognized content. A ping counts against the same host budget.

Only a recognized stop reason followed by message_stop and clean transport
exhaustion can expose a completed text body. Token/context exhaustion and
refusal never expose partial text as completed. Unsupported continuation
reasons are rejected. No tool is executed. The host must not retry on
uncertain external effects.

Usage in message_delta is cumulative, not additive. Input identity is stable
for this non-cached single-message profile; the last delta's output count must
not decrease. An initial output observation is not a final count. A final
usage observation is published once, only after message_stop. Missing final
counts stay unknown, including an earlier cumulative output followed by a
delta without usage. A terminal output count may be observed even when input
is absent; authoritative accounting counts remain null. Nonzero cache,
thinking or server-tool usage in this profile is refused rather than
misrepresented by an uncached two-counter schema. A real zero is preserved,
and an overrun is not clipped. No token observation is a bill or authorizes
a monetary settlement.

## Test and requirement traceability

| Requirement | Development checks | Remaining |
| --- | --- | --- |
| KC-AI-010-R04/R11 | Host bytes/events/deadline, ordered blocks, no text on interruption, unsupported tool/thinking rejection | Transport deadline and independent cancellation on an admitted release |
| KC-AI-010-R08 | Strict JSON, named event/type agreement, model binding, exact key and integer validation, unsupported features | Independent provider/admission review |
| KC-AI-010-R09/R12 | Cumulative usage, missing final counts, observed overrun, invalidation, same durable hold in common fixture | Real provider usage and independently authorized settlement |
| KC-AI-010-R07 | Both Chat Completions and Anthropic Messages share the actual Service Client compatibility harness and synthetic negative scenarios | Live provider capability and transport release admission; complete T07 remains NOT_RUN |

Unit tests: `tests/Unit/Integration/AnthropicMessages/TextStreamTest.php`.
Common compatibility fixtures: `tools/p4/check.py` and `tools/p4/probe.php`;
the exact current stacked Service Client candidate is recorded in the
[P4 compatibility experiment](P4-POST-COMPATIBILITY.md). The runner uses
loopback only, synthetic marker checks instead of credentials, one POST when
dispatched, no POST for trusted local refusal, and a Database-backed hold.
Normal and optimized Python modes enforce the same explicit assertions.

This profile does not establish actual model compatibility, live inference,
provider credentials, independent cancellation, remote deadlines, TLS,
production quota state, a public ChatProvider contract, a billed cost,
complete embeddings (P5), or release admission.
