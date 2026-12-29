# ADR-002: Add shared mechanisms to the components that own them

- Status: Accepted
- Date: 2026-12-22
- Amendment: 2026-12-25 (K1, maintainer accepted)

## Context

At the original decision on 2026-12-22, the AI packages needed three
mechanisms that no component offered them:

- **Strict JSON.** `mcp`, `ai-platform` and `ai-agent` refuse duplicate keys and
  bind a decision to the digest of a canonical text. `kariricode/serializer`
  decodes with `json_decode()`, which keeps the last of two equal keys. No
  public component implements RFC 8785, the candidate that the invocation
  lifecycle of `ai-agent` names.
- **An authorization port.** `mcp` and `ai-agent` both need a decision from
  `kariricode/authorization`. Its `Authorizer` interface is local to that
  package, and so are three value types of its signatures.
- **A stream opened by a POST.** Model providers stream the answer to a POST.
  `SseTransport` of `kariricode/service-client` always sends a GET, and its
  parser is `@internal`.

Each AI package could carry its own version. This code decides what is refused,
so copies that drift apart would accept different input.

## Decision

Add each mechanism once, to the component that owns its domain. An AI package
does not carry a copy.

| Mechanism | Owner | Needed by |
| --- | --- | --- |
| A JSON reader that refuses duplicate keys, and RFC 8785 canonicalization | `kariricode/serializer` | The first slices of `mcp`, `ai-platform`, `ai-agent` and `ai-knowledge` (M1, P1, A1, K1) |
| The `Authorizer` port | `kariricode/contract`, as a proposal | M1 and A1, which use an adapter in `Integration/` until Contract accepts it |
| A stream opened by a POST | `kariricode/service-client`, in a minor release | The provider adapters of `ai-platform` (P4) |

The K1 amendment records the decision already accepted in [AI Knowledge
ADR-002][knowledge-lineage]. Its lineage digest follows RFC 8785 using the
original validated values. Validate exact numeric values before canonicalizing;
reject values that the selected canonicalizer cannot faithfully represent. The
digest does not replace source, invocation or authorization checks. Storage
domain ranges and dependency admission remain K1 entry obligations.

This record sets the direction. It does not authorize a change in those
repositories: each one takes its own pull request, decision record and gates.
The transport also waits for the Service Client compatibility spike that the
[portfolio](../architecture/PORTFOLIO.md) requires.

## Consequences

- M1, P1, A1 and K1 cannot be delivered before a release of `kariricode/serializer`
  has the strict reader and the canonicalization. That work comes first.
- `mcp`, `ai-platform`, `ai-agent` and `ai-knowledge` require a compatible
  admitted release of `kariricode/serializer`, which requires `ext-dom`, `ext-libxml` and
  `ext-mbstring`.
- The proposal to Contract has to settle `AuthorizationContext`,
  `AuthorizationResult` and `ResourceIdentifier` too, so it is more than moving
  one interface.
- None of the three owners depends on an AI package, so the dependency direction
  of the portfolio holds.

## Alternatives Considered

- **A copy in each AI package.** Rejected: separate implementations of one refusal
  rule and separate sets of tests can drift.
- **A new package for strict JSON.** Rejected: JSON already has an owner, and a
  package of its own is one more release to sign and maintain.
- **The `Serializer` port of Contract instead of the concrete reader.** Rejected
  for this use: the port does not promise to refuse a duplicate key, so an
  application could bind a lax implementation and open the gate unnoticed.
- **An `Authorizer` that stays local.** It works, and it is what happens until
  Contract decides. It leaves two packages with the same adapter.
- **A streaming transport inside `ai-platform`.** Rejected: TLS verification,
  timeouts and retries already live in `kariricode/service-client`, and a second
  client would repeat them.

## References

- [Conformance blueprint](https://github.com/KaririCode-PHP/ai-platform/blob/a228d911f50c4d32d601aa338b13582185539b58/docs/how-to/conformance-blueprint.md), decisions D-02,
  D-03 and D-05.
- [Cross-component invariants](../architecture/INVARIANTS.md) and
  [portfolio](../architecture/PORTFOLIO.md).
- [RFC 8785, JSON Canonicalization Scheme](https://www.rfc-editor.org/rfc/rfc8785).
- Code read on 2026-12-22:
  [`JsonEncoder`](https://github.com/KaririCode-PHP/serializer/blob/6fdc7112fbd32593f3c8312d30233cd14cb57339/src/Core/Encoder/JsonEncoder.php),
  [`Authorizer`](https://github.com/KaririCode-PHP/authorization/blob/be0d650df9612741ec7c4a4a29f60f4f3304577b/src/Contract/Authorizer.php),
  [`SseTransport`](https://github.com/KaririCode-PHP/service-client/blob/e08fdf7fb9e5ee293a27ed136a0e0a5e50654de9/src/Core/Transport/SseTransport.php)
  and the [`Serializer` port](https://github.com/KaririCode-PHP/contract/blob/4a3263ef4f2353ec5f5e23020032aa49c144fd51/src/Serializer/Serializer.php).

[knowledge-lineage]: https://github.com/KaririCode-PHP/ai-knowledge/blob/664f7b700a30e5b1dab970abbcc690e57c5bd7c0/docs/adr/ADR-002-lineage-canonicalization.md
