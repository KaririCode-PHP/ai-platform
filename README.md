# KaririCode AI Platform

[![CI](https://github.com/KaririCode-PHP/ai-platform/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/ai-platform/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![Status](https://img.shields.io/badge/status-experimental-orange)](#status)
[![ARFA](https://img.shields.io/badge/ARFA-1.3%20target-blue)](#conformance)
[![ASVS](https://img.shields.io/badge/ASVS-5.0%20target-blue)](SECURITY.md)
[![Spec](https://img.shields.io/badge/Spec-4.11.0-blue)](https://github.com/KaririCode-PHP/specification/releases/tag/v4.11.0)

Typed answers from a language model, checked before you use them, with a cost limit for each tenant.

A model answers with text. It may add a field, write `"42"` where you need `42`, or claim that an unpaid invoice is
paid, and it costs money each time. With this library you describe the answer that you expect. An answer that does
not fit never becomes a value in your code. The cost of a call is reserved before the call leaves, and it stays
reserved until somebody whom you trust confirms what the provider charged.

It works in any PHP 8.4 application, without a framework. The budget needs a SQL database; the checked answers need
no service of their own.

## Contents

- [Status](#status)
- [Overview](#overview)
- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Limits](#limits)
- [Architecture](#architecture)
- [Ecosystem](#ecosystem)
- [Conformance](#conformance)
- [Compatibility](#compatibility)
- [Development](#development)
- [Documentation](#documentation)
- [Security](#security)
- [Contributing](#contributing)
- [Changelog](#changelog)
- [License](#license)

## Status

Not released yet: there is no version on Packagist. The provider, the checked answers, the budget and the signed
charges work today. Everything public is experimental.

## Overview

You give a prompt and a closed schema. The answer passes four gates, in this order:

1. **Identity and size.** It comes from the provider and revision that you configured, and it is not too long or too
   deeply nested.
2. **Outcome.** The provider says that the answer is complete. A refusal or a cut answer gives no value.
3. **Strict JSON and schema.** No duplicate name, no unknown field, no missing field, no converted type.
4. **Meaning.** Your own rule accepts it. The schema cannot know that a paid invoice needs a payment date; you do.

| You want to | Use | See |
|---|---|---|
| read an order, an amount or a category out of a text | `BoundedChatModel` | [Usage](#usage) |
| reach a remote or a local model | `ChatCompletionsProvider` | [ADR-008](docs/adr/ADR-008-one-bounded-request-per-call.md) |
| refuse an answer that is well formed and still wrong | `SemanticRule` | [Usage](#usage) |
| stop a tenant from spending more than its limit | `GovernedInferenceExecutor` with a `BudgetStore` | [Guide](docs/how-to/govern-a-model-call.md) |
| settle a call whose bill comes later | your `ChargeAuthority`, or a signed charge | [Guide](docs/how-to/run-the-budget.md) |

**Boundaries.** The library decides whether an answer is usable, never whether an action is allowed. An answer that
proposes a refund is data; your authorization decides about the refund. You name the tenant, the prices and the
limits, and you confirm the charges: the library has no price list and trusts no cost that a provider claims in its
answer. To run tools, use [`kariricode/mcp`](https://github.com/KaririCode-PHP/mcp); for a run of several steps with
approvals, use [`kariricode/ai-agent`](https://github.com/KaririCode-PHP/ai-agent).

## Features

- **Typed answers.** A closed schema of objects, bounded strings and integers, up to 512 levels deep. The result is
  a tree of read-only values. [Usage](#usage)
- **One provider for many servers.** It speaks the Chat Completions format, as most remote services and most servers
  for local models do. One call is one request, with a limit on the output; nothing is repeated.
  [ADR-008](docs/adr/ADR-008-one-bounded-request-per-call.md)
- **No conversion.** `"3"`, `3.0` and `3e0` are not the integer `3`, and two members with one name are refused.
  [ADR-004](docs/adr/ADR-004-p1-bounded-chat.md)
- **Quiet failures.** An exception has a fixed text and a code. It never holds the prompt, the answer or the message
  of the provider. [KC-AI-010](docs/spec/KC-AI-010.md)
- **A budget in integers.** Amounts are millionths of a currency unit. The ceiling of a call is reserved in one
  transaction, so calls that run at the same time cannot exceed the limit together.
  [How the budget counts](docs/explanation/accounting.md)
- **One attempt at a time.** While the cost of a call is unknown, the same question is not asked again, even when a
  queue delivers the message twice. A reservation is good for one question, and another one is refused.
  [ADR-005](docs/adr/ADR-005-reservation-attempt-cardinality.md)
- **An unknown cost stays reserved.** After a timeout the ceiling is held. Nothing turns it into zero. A process that
  died leaves a reservation that a job can find. [Guide](docs/how-to/run-the-budget.md#end-the-calls-of-a-process-that-died)
- **The answer waits for its cost.** You get it when the charge is confirmed. Until then you hold an object that
  shows nothing of it, and asking again calls no model. [Guide](docs/how-to/govern-a-model-call.md)
- **Signed charges.** Your billing process signs what a call cost with Ed25519. The library checks the signature and
  the reservation that it belongs to. [Guide](docs/how-to/run-the-budget.md#book-the-bills)
- **PostgreSQL, MySQL, MariaDB and SQLite** through
  [`kariricode/database`](https://github.com/KaririCode-PHP/database), with the tables in
  [`resources/database/`](resources/database).

## Requirements

PHP ^8.4 with ext-mbstring, `kariricode/exception` ^3.0 and `kariricode/serializer` ^5.0. To reach a model:
`kariricode/service-client` ^6.0, and ext-openssl for https. For the budget: `kariricode/database` ^5.2 and one of the
four databases. For signed charges: ext-sodium.

## Installation

```bash
composer require kariricode/ai-platform
```

Until the first release, clone the repository and run `composer install` in it.

## Usage

This example asks whether an invoice is paid. The provider answers from memory, so it runs without a model, a key or
a network. Save it as `invoice.php` and run `php invoice.php`.

```php
<?php

use KaririCode\AI\Platform\Contract\ChatProvider;
use KaririCode\AI\Platform\Contract\SemanticRule;
use KaririCode\AI\Platform\Core\BoundedChatModel;
use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Enum\ChatStatus;
use KaririCode\AI\Platform\Enum\ProviderOutcome;
use KaririCode\AI\Platform\ValueObject\CapabilitySet;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\IntegerSchema;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\ProviderResponse;
use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
use KaririCode\AI\Platform\ValueObject\StringSchema;
use KaririCode\AI\Platform\ValueObject\StructuredValue;

if (!class_exists(BoundedChatModel::class)) {
    require_once __DIR__ . '/vendor/autoload.php';
}

$provider = new class implements ChatProvider {
    public function capabilities(): CapabilitySet
    {
        return new CapabilitySet(ChatCapability::StructuredResponse);
    }

    public function complete(ChatRequest $request): ProviderResponse
    {
        // a real provider sends $request->prompt and $request->schema to a model
        return new ProviderResponse(
            provider: 'demo',
            revision: '1',
            outcome: ProviderOutcome::Completed,
            body: '{"invoice":42,"status":"unpaid"}',
        );
    }
};

$rule = new class implements SemanticRule {
    public function accepts(StructuredValue $value): bool
    {
        return $value->fields['invoice'] === 42
            && in_array($value->fields['status'], ['paid', 'unpaid', 'unknown'], true);
    }
};

$model = new BoundedChatModel(
    provider: $provider,
    policy: new ResponsePolicy(provider: 'demo', revision: '1', maxBytes: 4_096, maxDepth: 8),
    semantics: $rule,
);

$result = $model->chat(new ChatRequest(
    prompt: 'Invoice 42 was due on 2026-12-20. The bank shows no payment for it. Is it paid?',
    capability: ChatCapability::StructuredResponse,
    schema: new ObjectSchema([
        'invoice' => new IntegerSchema(minimum: 1, maximum: 999_999),
        'status' => new StringSchema(minLength: 1, maxLength: 16),
    ]),
));

assert($result->status === ChatStatus::Succeeded);
assert($result->value?->fields['status'] === 'unpaid');

echo $result->value?->fields['status'], "\n";
```

It prints `unpaid`. Change the body and see what happens:

| The body | What `chat()` does |
|---|---|
| `{"invoice":42,"status":"unpaid"}` | returns the value |
| `{"invoice":"42","status":"unpaid"}` | throws `InvalidStructuredResponseException`: text where the schema asks for an integer |
| `{"invoice":42,"status":"unpaid","note":"x"}` | throws `InvalidStructuredResponseException`: a field that nobody asked for |
| `{"invoice":42,"status":"maybe"}` | throws `InvalidSemanticResponseException`: your rule refused it |

A provider that answers `ProviderOutcome::Refused` or `Incomplete` gives a result without a value, not an exception.

To put a limit on the cost, give the same `$model` to a `GovernedInferenceExecutor`.
[Govern the cost of a model call](docs/how-to/govern-a-model-call.md) shows the whole way, with an example that runs.

## Limits

The library does not:

- create embeddings;
- stream an answer. It arrives whole or not at all;
- use the tool calls of a provider's protocol. A model proposes a tool as a structured answer, and your application
  decides about it;
- write traces, metrics or logs.

[ADR-007](docs/adr/ADR-007-scope-of-the-first-release.md) gives the reasons. Know these as well:

- `ResponsePolicy` sees an answer when it is already in memory. `ChatCompletionsProvider` stops at 2 MiB before that;
  in a provider of your own, limiting the download is your work.
- The timeout of `ChatCompletionsProvider` limits each wait for data, not the whole call.
- The schema knows objects, strings and integers. There is no list, no decimal number, no boolean and no enumeration;
  a semantic rule narrows a string down.
- One account has one currency and one price revision at a time.
- A call that cost more than its ceiling blocks the account until a person has looked at it.
- An answer whose cost is not confirmed lives in memory only. It is lost when its process ends.
- An answer that passes all four gates can still be wrong. The gates check its form and your rule, not the truth.

## Architecture

```text
your application
  └─ GovernedInferenceExecutor     reserve, call, settle
       ├─ BudgetStore              the account of the tenant, in SQL
       ├─ ChargeAuthority          what a call really cost
       └─ BoundedChatModel         the four gates
            ├─ ChatProvider        reaches the model
            └─ SemanticRule        your own check of the meaning
```

No database transaction is open while a model works. `BoundedChatModel` knows nothing about money and can be used
alone.

## Ecosystem

- [KaririCode MCP](https://github.com/KaririCode-PHP/mcp) offers tools of your application over the Model Context
  Protocol.
- [KaririCode AI Agent](https://github.com/KaririCode-PHP/ai-agent) runs several steps with approvals and
  checkpoints.
- [KaririCode AI Knowledge](https://github.com/KaririCode-PHP/ai-knowledge) finds passages inside one tenant and
  keeps where they came from.

The four are independent of each other. [The portfolio](docs/architecture/PORTFOLIO.md) says which one owns what.

## Conformance

| Standard | Declared |
|---|---|
| KaririCode Specification | 4.11.0 is the one that the code follows |
| ARFA 1.3 | no level |
| OWASP ASVS 5.0 | no level |

The requirements of the library are in [KC-AI-010](docs/spec/KC-AI-010.md), and
[tests/traceability.csv](tests/traceability.csv) names the test behind each of them.

## Compatibility

Every public type is experimental in 0.1: a minor version may change it, and the changelog says how to upgrade.
`composer require` writes `^0.1.0`, which does not take 0.2.0 by itself. A type or a member marked `@internal` can change
in any version. The numbers of the error codes keep their meaning. The texts of exceptions and the speed are no part of
the promise. [ADR-009](docs/adr/ADR-009-no-stable-type-yet.md) says what has to settle before a type becomes stable.

PHP 8.4 and 8.5 are tested, and PostgreSQL, MySQL, MariaDB and SQLite.

## Development

`composer check` runs every check of the library with
[KaririCode DevKit](https://github.com/KaririCode-PHP/devkit). Single ones are `composer test`, `composer phpstan`,
`composer psalm`, `composer mutation` and `composer docs-check`.

`php tools/prove-budget.php sqlite` starts 4 and then 16 processes that compete for one account.
`bash tools/ci/prove-budget-on.sh mysql mysql:8.4` does the same on a server in a container. It takes `pgsql` and
`mariadb` as well.

`php tools/ask-a-model.php http://127.0.0.1:11434/v1 qwen2.5-coder:7b` asks a real model through the whole library, and
says for each call whether it ended as it must. Run it when you connect a new server.

A second reader in Python checks the shared fixtures without any code of the library:

```bash
python3 -m pip install -r tools/requirements.txt
python3 tools/verify-p1-fixtures.py
```

## Documentation

- [Govern the cost of a model call](docs/how-to/govern-a-model-call.md): from the reservation to the bill.
- [Run the budget](docs/how-to/run-the-budget.md): accounts, bills that come later, and calls of a process that died.
- [KC-AI-010](docs/spec/KC-AI-010.md): what the library must do, and the tests that show it.
- [ADR-004](docs/adr/ADR-004-p1-bounded-chat.md): the chat boundary.
- [ADR-005](docs/adr/ADR-005-reservation-attempt-cardinality.md): reservations and attempts.
- [ADR-006](docs/adr/ADR-006-governed-inference-execution.md): the governed call and its evidence.
- [ADR-007](docs/adr/ADR-007-scope-of-the-first-release.md): what 0.1.0 leaves out.
- [ADR-008](docs/adr/ADR-008-one-bounded-request-per-call.md): the request to a model, and everything that can come back.
- [ADR-009](docs/adr/ADR-009-no-stable-type-yet.md): what a version promises.
- [How the budget counts](docs/explanation/accounting.md): the states of a reservation and the sums behind a refusal.
- [Invariants](docs/architecture/INVARIANTS.md) and [portfolio](docs/architecture/PORTFOLIO.md) of the four AI
  libraries.

## Security

Report a weakness in private, as [SECURITY.md](SECURITY.md) describes.

## Contributing

[AGENTS.md](AGENTS.md) has the rules for a change. Open a small pull request with the test that shows the problem.

## Changelog

[CHANGELOG.md](CHANGELOG.md).

## License

[MIT](LICENSE).
