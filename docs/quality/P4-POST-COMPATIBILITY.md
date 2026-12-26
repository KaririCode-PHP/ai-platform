# P4 POST stream compatibility experiment

ADR-002 assigns HTTP to Service Client. This development probe targets
[Service Client #15](https://github.com/KaririCode-PHP/service-client/pull/15)
at `575e11c756bd33e41c2efa65fa900f93d8166933`. No Composer runtime dependency changes.

With AI Platform development dependencies installed, PHP 8.5 with PDO SQLite,
Python 3.12 and a trusted checkout of that exact Service Client revision,
run from the AI Platform repository root:

```sh
test "$(git -C ../service-client rev-parse HEAD)" = 575e11c756bd33e41c2efa65fa900f93d8166933 &&
python3 -O tools/p4/check.py php ../service-client
```

The runner starts a fresh IPv4 loopback server per case. PHP loads the
candidate source directly. Service Client owns HTTP, POST encoding, SSE parsing and the wire cap.
Serializer owns strict JSON decoding. Database owns the transaction.
The Python server supplies synthetic transcripts and counts requests only.
The synthetic dialect uses a call id, text
deltas, optional final usage and a DONE marker. The fixture verifies one
JSON POST per case. Raw bytes (512), event data bytes (256) and event
count (4) are separate limits. The idle timeout and observed event
deadline cannot interrupt a blocked process. The test runner provides
an outer process timeout.

Local development result on PHP 8.5.14 with Composer ClassLoader 2.8.12 with local source mappings
and SQLite: 14 cases passed in both Python modes. Controls include a
zero output count, missing usage, interrupted delivery, duplicate usage,
wrong correlation, data after usage or termination, malformed count,
duplicate JSON key, three independent capacity limits, HTTP 503 and
incorrect media type. The wrong-media fixture expects the shared ScCode::TransportError
category. That code alone cannot identify a media-type failure. Every case retains the original ceiling and rejects
redispatch on reservation replay. Only complete transcripts return usage.

This is a transport composition experiment. The dialect is synthetic.
Production provider mapping, TLS, credentials, hard cancellation,
preservation of provisional observations after interruption, durable
telemetry, PostgreSQL and monetary settlement remain unverified here.
The candidate requires independent release admission before runtime use.

## Interceptor isolation

The fixture now registers the shared unary AuthInterceptor and RetryInterceptor
(three attempts). It sends one explicit, non-secret marker via ServiceRequest.
Each loopback request must contain exactly one explicit marker and no marker
from the unary auth callback. The 503 case still requires exactly one POST.
Removing the explicit marker or injecting the unary marker fails the normal
case even when usage is correct. No credentials or model traffic are involved.

ServiceClient::stream routes through InterceptorPipeline::executeStream.
Only StreamInterceptor implementations participate there. Unary logging,
authentication, retry, circuit breaking and rate limiting cannot be assumed
on this path. See the [reuse review](AI-REUSE-REVIEW.md) before live traffic.
