# Security Policy

This repository contains pre-release design, verification material and a partial
runtime implementation, not a released runtime. Report weaknesses in the official specifications privately
through [GitHub security advisories](https://github.com/KaririCode-PHP/ai-platform/security/advisories/new)
or [security@kariricode.org](mailto:security@kariricode.org).
Do not submit credentials, customer information, or production dumps.

Application teams are responsible for their integration and operations. This
policy is not an additional warranty, a service-level commitment, incident
response for third-party systems, or permission to test any system. It does
not change the applicable license or legal obligations.

No runtime version is supported yet. No ASVS level is declared; a draft schema
is not certification. Runtime releases require independent evidence, the
official security gate and the release-admission process.

## P1 threat model

Local development, not admitted. The model response is untrusted even if its
transport was accepted, and no model runs a tool.

| Threat | Planned control | Evidence |
| --- | --- | --- |
| Unsupported feature or forged authority | Check explicit capabilities before dispatch; no model output grants a scope | P1-C02, P1-C08 — local boundary tests only |
| Malformed, duplicated, coercive or out-of-range numeric fields | Strict reader, closed schema, native integer type and semantic rules | P1-C04, P1-C06, P1-C07 — local fixture comparison only |
| Oversized, incomplete or wrong-revision response | Check bytes, depth, transport and terminal completion before decoding | P1-C05 — local boundary tests only |
| Disclosure through errors | Fixed failure messages and no raw prompt, response or secret | P1-C08 — local fixed-message tests only |
| Tampered dependencies or evidence | Pinned locks, verified DevKit, audits, SBOM and candidate-bound evidence | P1-C09 — NOT_RUN |

Applicable ASVS 5.0 review targets include V1.5.3 and V2.2.1 (strict input
validation), V2.3.1 (terminal/semantic validation), and V8.3.1/V8.4.1 where a
later authenticated tenant or effect boundary is used. The mapping is a plan,
not verified coverage. The independent reviewer must confirm applicability.
The owner-controlled scan configuration and policy remain external; neither
an agent nor this repository can grant its own exception.

## P2 budget decisions

Only the host supplies authenticated tenant, account, price and evidence.
The decision engine operates on a locked snapshot. A replay is never a
dispatch permit. Verify provider evidence before commit or release and
retain uncertain charges. A transaction failure must prevent dispatch.
The optional Database adapter checks an independently supplied tenant,
uses bound parameters and rejects nested transactions. Never bind tenant
identity from model output. The host must verify settlement authority,
restrict access to the writer and avoid capturing SQL parameters in event
listeners. The storage proof uses synthetic identities and cannot authorize
live traffic.

## The key of a provider

`ChatCompletionsEndpoint` gives a key to the HTTP client and shows it to nobody
else: it is not in a dump, in an exception or in the trace of one. A key that
would go over plain HTTP to another computer is refused. Without a key, plain
HTTP is allowed, and then everybody in that network can read the questions and
the answers.

Take the key from the secret store of your application, and never from the text
of a question. An HTTP client of your own has to keep the key out of its logs
itself.

## What an exception tells

The message of an exception is a fixed sentence. It holds no prompt, no answer
and no name of a tenant.

`BudgetStorageException` also carries what the database said, as its previous
exception. An operator needs it to find the cause. It can name a tenant, a
reservation or an SQL statement, so write it to your own log and never into an
answer to a client. Production sets `zend.exception_ignore_args=On`, which
keeps the arguments of the calls out of the trace.
