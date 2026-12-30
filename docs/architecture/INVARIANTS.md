# Cross-component invariants

These rules hold in all four KaririCode AI libraries. Each library tests the rules that its own code can break; this
page is not evidence for any of them.

1. **Authority is external to a probabilistic model.** A proposal, an authorized
   decision, execution and independently verified evidence are distinct. The
   model, RAG data and MCP metadata cannot grant authority or choose a tenant.
   Bind authenticated actor, tenant, tool, action, resource, canonical argument
   digest and expiry; reauthorize immediately before an effect. Reject duplicate
   JSON keys before canonicalization; specify a reviewed interoperable algorithm.
2. **Tenant isolation.** Scope every retrieval, cache key, memory, tool
   execution and audit lookup to authenticated context. Recheck access before
   materializing a retrieved source; tombstones are enforced before disclosure.
3. **Atomic budgeting.** Spent + reserved + requested <= limit at reservation
   time in one atomic transaction. Money uses integer micro-units and currency,
   with an immutable pricing revision. Identical requests are idempotent;
   mismatched reuse is rejected. Record actual overruns and block new calls.
4. **Unknown is not failure or absence.** Persist invocation and idempotency
   key before effect. After uncertain transmission or charge, keep the
   reservation and block blind retries until reliable reconciliation. Local
   cancellation does not prove remote cancellation. Fencing tokens apply only
   to resources that enforce them atomically; do not claim exactly-once delivery.
5. **Bounded execution and strict parsing.** Enforce deadlines, bytes, tokens,
   tool calls, retries and buffer size. Separately validate transport/version,
   completion state, strict JSON (no coercion), and semantic invariants. A
   partial tool call, truncated stream or safety refusal MUST NOT be executed.
   Absent authoritative usage remains unknown, never an assumed zero.
6. **MCP and identity.** Reject tokens issued for another service; verify
   issuer and audience according to the negotiated protocol and OAuth profile.
   Never pass a bearer token through to another resource. Protocol era and
   supported features are explicit; see the MCP repository for version details.
7. **Evidence is not authority.** A digest proves integrity, not truth.
   Distinguish retrieval provenance, citation support and engineering evidence.
   A model judge is not a trusted verifier. Missing evidence does not pass.
8. **Effect safety and recovery.** High-impact actions require independent
   authorization, policy-defined approval (including out-of-band consent or
   step-up where required), and enforceable resource-side scope. Preserve audit
   history, support emergency stop; never assert that undo occurred without proof.
9. **Concurrency and worker reuse.** Test simultaneous reservation, duplicate
   invocation, revocation/cancellation races, worker tenant reset and crash
   recovery. No user identity, mutable state or secrets may leak between runs.
10. **Documentation and performance.** Document trade-offs, prerequisite
    commands and actual measurements. Verify on PHP 8.4 and 8.5 before runtime
    release; do not invent a benchmark or bypass a gate.
