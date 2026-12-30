# AI package reuse review, 2026-12-26

Scope: Composer manifests, PHP source inventories and selected call paths
at the revisions below. Counts refer to PHP files under src. This review
does not establish behavioral equivalence across every library.

| Package and baseline | Files | Existing reuse | Responsibility retained locally |
| --- | ---: | --- | --- |
| AI Platform 421998a | 38 | Serializer StrictJsonReader, Exception and optional Database Connection | Model completion, per-stream limits, token evidence and spending reservations |
| AI Agent 6958a74 | 13 | AuthorizationBinding reads Contract ContextStorage and Identity and uses Serializer CanonicalJson | Expiration, target binding and invocation transitions. Matching identity alone cannot grant a tool permission. |
| AI Knowledge df3de3c | 0 | Contract, Exception and Serializer are declared | No PHP retrieval implementation to assess. Keep research scripts outside runtime. |
| MCP 765993f | 75 | Contract RateLimiter and Identity, PSR logging, Serializer and optional Authorization, Idempotency and OpenApi adapters | Wire constraints, supervised process boundaries and tool dispatch |

## Findings and acceptance checks

1. **Streaming policy is separate.** The [Service Client candidate](https://github.com/KaririCode-PHP/service-client/tree/575e11c756bd33e41c2efa65fa900f93d8166933)
   supplies POST, SSE parsing, raw limits and a stream interceptor pipeline.
   The [loopback experiment](P4-POST-COMPATIBILITY.md) demonstrates that
   unary auth and retry controls do not transfer. Require a reviewed
   stream credential path and an admitted transport before provider traffic.
   Test denial before dispatch, bounded time, cancellation and secret
   redaction. Never infer that retry is safe after uncertain dispatch.
2. **The MCP wire key overlaps Idempotency.** Operation::key implements
   ADR-003 without a mandatory store. The [integration test](https://github.com/KaririCode-PHP/mcp/commit/3b3dc2aea01d81f9fca50aa06af4e57349e13c11)
   compares the wire rule with the default KeyFormat. A local comparison
   against Idempotency efb3320 covered 3,072 combinations of four lengths,
   three positions and 256 bytes. Keep compatibility under test while the
   package is optional. MCP currently aliases dev-main as 1.1.1 for tests.
   Verify a stable admitted dependency before release.
3. **Similar limits have different units.** Validator LengthRule measures
   characters. Platform StringSchema also requires valid UTF-8. Agent
   InvocationText prechecks byte size and rejects empty identifiers.
   StreamBudget counts bytes and events. None supplies a monetary charge.
   Do not collapse these into a single validation or rate limiting rule.
4. **Trace strings are untrusted.** MCP RequestMeta checks the shape of
   traceparent for logging. If distributed tracing is enabled, use
   Observability W3CTraceContext for extraction at the integration edge.
   A log label is insufficient for parent span admission.

## Composition decisions for the next adapters

| Concern | Existing owner and boundary |
| --- | --- |
| Settings and wiring | Configurator and Contract Configuration/ConfigProvider at the host. Register optional adapters via Contract DI/ServiceProvider. Do not make Framework depend on AI. |
| Resilience | Contract Resilience ports and the Circuit Breaker and Rate Limiter packages. Apply policies explicitly on the stream path. Keep charge reconciliation separate. |
| Logs and tracing | Logging and Observability at the host. Verify the PSR bridge for MCP. Exclude prompts, arguments, credentials and full retrieved content from diagnostics. |
| Caching | Cache only after tenant, authorization, index revision and invalidation tests. Cache entries cannot replace durable reservations or evidence. |
| Events | Event Dispatcher for local notifications after commit. A local event cannot guarantee durable outbox delivery. |
| Retrieval | Keep SQL and transactions in a Database adapter. Require tenant isolation and revocation tests before adding retrieval caches. |

Follow [ADR-002](../adr/ADR-002-shared-mechanism-owners.md) and the
[portfolio](../architecture/PORTFOLIO.md). No new runtime dependency
or shared port was added by this review.
