# KaririCode AI Platform

[![CI](https://github.com/KaririCode-PHP/ai-platform/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/ai-platform/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![Spec](https://img.shields.io/badge/Spec-4.12.0-blue)](https://github.com/KaririCode-PHP/specification/releases/tag/v4.12.0)

Typed answers from a language model, checked before you use them, with a cost limit for each tenant.

A model answers with text. It can add a field, write `"42"` where you need `42`, or call an unpaid invoice paid, and it
costs money each time. With this library you describe the answer that you expect, and an answer that does not fit never
becomes a value in your code. The cost of a call is reserved before the call leaves. It stays reserved until somebody
whom you trust confirms what the provider charged.

Use it to read an order out of an e-mail, to sort support requests into categories of your own, or to offer such a
feature to many customers without one of them using up the money of the others. It works in any PHP 8.4 application,
without a framework, with a model of a remote service or on your own computer. The checked answers need nothing else;
the cost limit needs a SQL database.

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
- [Errors](#errors)
- [Conformance](#conformance)
- [Compatibility](#compatibility)
- [Development](#development)
- [Documentation](#documentation)
- [Security](#security)
- [Contributing](#contributing)
- [Changelog](#changelog)
- [License](#license)

## Status

0.1.0 is the first version. Everything on this page works in it, and every public type is experimental: a later 0.x
version may change it. [ADR-009](docs/adr/ADR-009-no-stable-type-yet.md) says what has to settle before a type becomes
stable, and [ADR-007](docs/adr/ADR-007-scope-of-the-first-release.md) says what was left out and why.

## Overview

You give a prompt and a closed schema. The answer passes four gates, in this order:

1. **Identity and size.** It comes from the provider and the revision that you configured, and it is neither too long
   nor too deeply nested.
2. **Outcome.** The provider says that the answer is complete. A refusal or a cut answer gives no value.
3. **Strict JSON and schema.** No name twice, no unknown field, no missing field, no converted type.
4. **Meaning.** Your own rule accepts it. The schema cannot know that a paid invoice needs a payment date; you do.

| You want to | Use | See |
|---|---|---|
| read an order, an amount or a category out of a text | a request with a schema, and the four gates | [Usage](#usage) |
| reach a remote or a local model | the provider for the Chat Completions format | [Ask a real model](#ask-a-real-model) |
| refuse an answer that is well formed and still wrong | a semantic rule of your own | [Usage](#usage) |
| stop a tenant from spending more than its limit | the governed call with a budget | [Limit the cost](#limit-the-cost) |
| ask a question once, although a queue delivers it twice | a reservation id that stays the same | [Guide](docs/how-to/govern-a-model-call.md#choose-the-identifiers) |
| settle a call whose bill comes later | a charge authority, or signed charges | [Guide](docs/how-to/run-the-budget.md#book-the-bills) |
| see what each call cost, how long it took and why it was refused | an event after each governed call | [Guide](docs/how-to/govern-a-model-call.md#watch-the-calls) |

**What stays in your application.** The library decides whether an answer is usable, never whether an action is allowed.
An answer that proposes a refund is data; your authorization decides about the refund. You name the tenant, the prices
and the limits, and you confirm the charges. The library has no price list and believes no cost that a provider or a
model claims. To let a model use tools, take [`kariricode/mcp`](https://github.com/KaririCode-PHP/mcp). For a run of
several steps with approvals, take [`kariricode/ai-agent`](https://github.com/KaririCode-PHP/ai-agent).

## Features

- **Describe an answer.** An object with texts and whole numbers between limits, and with other objects, up to 512
  levels deep. A prompt can have a system text (`ChatRequest`, `ObjectSchema`, `StringSchema`, `IntegerSchema`,
  `ChatCapability`; [Usage](#usage)).
- **Check it and get a value.** The four gates, and a tree of read-only values behind them. `"3"`, `3.0` and `3e0` are
  not the integer `3`. A refused or an unfinished answer is a result without a value, and a wrong one is an exception
  (`ChatModel`, `BoundedChatModel`, `ResponsePolicy`, `SemanticRule`, `ChatResult`, `ChatStatus`, `StructuredValue`;
  [Usage](#usage)).
- **Reach a model.** One provider speaks the Chat Completions format, as most remote services and most servers for local
  models do. One call is one request, with a limit on the output and a timeout; nothing is repeated. The key is not sent
  over plain HTTP to another computer, and nothing shows it (`ChatCompletionsProvider`, `ChatCompletionsEndpoint`,
  `OutputLimit`; [ADR-008](docs/adr/ADR-008-one-bounded-request-per-call.md)).
- **Bring a provider of your own.** Two methods connect any other model, or a stand-in for your tests (`ChatProvider`,
  `CapabilitySet`, `ProviderResponse`, `ProviderOutcome`; [Usage](#usage)).
- **Limit the cost.** The governed call reserves the most that a call may cost, makes it, and gives the answer out when
  its cost is confirmed. Until then you hold an object that shows nothing of the answer, and asking again calls no model
  (`GovernedInferenceExecutor`, `GovernedResult`, `SettlementStatus`, `WithheldAnswer`;
  [Guide](docs/how-to/govern-a-model-call.md)).
- **Keep the accounts.** An account for each tenant in PostgreSQL, MySQL, MariaDB or SQLite, in millionths of a currency
  unit. Calls that run at the same time cannot exceed the limit together. A reservation is good for one question, and a
  question has one open attempt. A process that died leaves a reservation that a job can find (`BudgetStore`,
  `DatabaseBudgetStore`, `Reservation`, `ReservationKey`, `BudgetScope`, `RequestDigest`, `BudgetEntry`, `BudgetState`,
  `BudgetDecision`; [Guide](docs/how-to/run-the-budget.md)).
- **Confirm a cost.** Only an authority that you choose settles a call: a few lines of your own, or charges that your
  billing process signs with Ed25519. An unknown cost stays reserved and never becomes zero (`ChargeAuthority`,
  `DatabaseChargeAuthority`, `ChargeReceipt`, `ChargeReceiptJson`;
  [Guide](docs/how-to/govern-a-model-call.md#choose-who-confirms-a-cost)).
- **Watch the calls.** A closure of yours hears how each governed call ended: the reservation, the status, the cost and
  the time, and no text (`GovernedCallFinished`, `GovernedOperation`;
  [Guide](docs/how-to/govern-a-model-call.md#watch-the-calls)).
- **Failures that tell nothing private.** An exception has a fixed text and a code. It never holds the prompt, the
  answer or the words of the provider (`PlatformCode`; [Errors](#errors)).

## Requirements

| Requirement | Needed for |
|---|---|
| PHP ^8.4 (64-bit) with ext-mbstring, ext-dom and ext-libxml | everything (the last two for `kariricode/serializer`) |
| `kariricode/exception` ^3.0, `kariricode/serializer` ^5.0 | everything (Composer installs them) |
| `kariricode/service-client` ^6.1, and ext-openssl for https | `ChatCompletionsProvider` |
| `kariricode/database` ^5.2, and PostgreSQL, MySQL, MariaDB or SQLite with its PDO driver | the budget and the signed charges |
| ext-sodium | the signed charges |

## Installation

```bash
composer config repositories.kariricode-ai-platform vcs https://github.com/KaririCode-PHP/ai-platform
composer require -W kariricode/ai-platform kariricode/service-client kariricode/database
```

`kariricode/service-client` reaches a model and `kariricode/database` limits the cost: leave out what you do not use.
Both need `kariricode/contract` 2.x. With `-W` Composer may put it in the place of 3.0, when your project has that
already.

The first line is needed for as long as the package is not listed on Packagist. The tables of the budget are two SQL
files in [`resources/database/`](resources/database).

## Usage

This example asks whether an invoice is paid. The provider answers from memory, so it runs without a model, a key or a
network. Save it as `invoice.php` and run `php invoice.php`.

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

### Ask a real model

Put another provider and its policy into the example above, and the same question goes to a server that answers in the
Chat Completions format:

```php
// illustrative: goes on from the example above, and needs a server with this model
use KaririCode\AI\Platform\Integration\ServiceClient\ChatCompletionsEndpoint;
use KaririCode\AI\Platform\Integration\ServiceClient\ChatCompletionsProvider;
use KaririCode\AI\Platform\ValueObject\OutputLimit;

$endpoint = new ChatCompletionsEndpoint('http://127.0.0.1:11434/v1');   // a remote service: https, and its key
$model = new BoundedChatModel(
    provider: new ChatCompletionsProvider(
        client: $endpoint->client(),
        model: 'qwen2.5-coder:7b',
        limit: OutputLimit::maxTokens(512),
        timeoutSeconds: 60.0,
    ),
    policy: new ResponsePolicy(ChatCompletionsProvider::NAME, 'qwen2.5-coder:7b', maxBytes: 4_096, maxDepth: 8),
    semantics: $rule,
);
```

[The guide](docs/how-to/govern-a-model-call.md#ask-a-real-model) says what to look at when you connect a new server.

### Limit the cost

Give the same model to a `GovernedInferenceExecutor`, with the account of the tenant and with the authority that knows
what a call really cost:

```php
// illustrative: needs the tables and an account, which the guide sets up
$executor = new GovernedInferenceExecutor($model, $store, $authority);
$governed = $executor->execute('acme', $reservation, $request);

$answer = $governed->result?->value;    // there when the cost is confirmed
$waiting = $governed->withheld;         // there when the bill comes later: $executor->settle('acme', $waiting)
```

When the account has no room, no model is called, and `$governed->decision` says why.
[Govern the cost of a model call](docs/how-to/govern-a-model-call.md) shows the whole way in one example that runs.

## Limits

The library does not:

- create embeddings;
- stream an answer. It arrives whole or not at all;
- use the tool calls of a provider's protocol. A model proposes a tool as a structured answer, and your application
  decides about it;
- write traces, metrics or logs. It tells you [how each call ended](docs/how-to/govern-a-model-call.md#watch-the-calls), and
  you write it down.

[ADR-007](docs/adr/ADR-007-scope-of-the-first-release.md) gives the reasons. Know these as well:

- The schema knows objects, texts and integers. There is no list, no decimal number, no boolean and no enumeration; a
  semantic rule narrows a text down.
- An answer that passes all four gates can still be wrong. The gates check its form and your rule, not the truth.
- `ResponsePolicy` sees an answer when it is already in memory. `ChatCompletionsProvider` stops before that, at 2 MiB of
  body or at 10,000 lists, objects and members in it, and `kariricode/service-client` stops at 256 KiB of headers. In a
  provider of your own, limiting the download is your work.
- Reading an answer can take 110 times its bytes in memory: about 110 MB at the highest `maxBytes`, which is 1 MiB, and
  half a megabyte at 4,096.
- The timeout of `ChatCompletionsProvider` limits each wait for data, not the whole call
  ([ADR-008](docs/adr/ADR-008-one-bounded-request-per-call.md)).
- `ChatCompletionsProvider` sends no name of the reservation and does not pass on the id of a response. To match a bill
  with its call, [add a header of your own](docs/how-to/run-the-budget.md#book-the-bills) that your provider or your
  gateway keeps.
- One account has one currency and one price revision at a time
  ([ADR-005](docs/adr/ADR-005-reservation-attempt-cardinality.md)).
- A call that cost more than its ceiling blocks the account until a person has looked at it.
- An answer whose cost is not confirmed lives in memory only. It is lost when its process ends
  ([ADR-006](docs/adr/ADR-006-governed-inference-execution.md)).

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

No database transaction is open while a model works. `BoundedChatModel` knows nothing about money and can be used alone.

| Folder | What is there |
|---|---|
| `src/Contract` | The five interfaces of the picture above, for an implementation of your own |
| `src/Core`, `src/ValueObject`, `src/Enum`, `src/Event` | The gates, the governed call, the values and the event. They know no SQL and no HTTP |
| `src/Integration/ServiceClient` | The provider. It is loaded only when you use it |
| `src/Integration/Database` | The budget and the signed charges. They are loaded only when you use them |
| `src/Exception` | The failures and their codes |
| `resources/database` | The tables |

## Ecosystem

- [kariricode/service-client](https://github.com/KaririCode-PHP/service-client) sends the requests to a model.
- [kariricode/database](https://github.com/KaririCode-PHP/database) opens the connections and the transactions.
- [kariricode/mcp](https://github.com/KaririCode-PHP/mcp) offers tools of your application over the Model Context
  Protocol.
- [kariricode/ai-agent](https://github.com/KaririCode-PHP/ai-agent) runs an action that a model proposed, once, after
  your policy allowed it.
- [kariricode/ai-knowledge](https://github.com/KaririCode-PHP/ai-knowledge) finds passages of your documents that this
  person may read.

None of the four AI libraries needs another one. [The portfolio](docs/architecture/PORTFOLIO.md) says which of them does
what.

## Errors

A refused answer, an account without room and a bill that is not there yet are results. An exception means that a value
could not be made or a step could not be done, and its family says who can change that:

| Code | Exception | Family | When |
|---|---|---|---|
| `AIP_5700` | `InvalidStructuredResponseException` | Runtime | The answer is not strict JSON, or it does not fit the schema |
| `AIP_5701` | `InvalidResponseSchemaException` | Configuration | A schema that no answer could fill |
| `AIP_5702` | `InvalidProviderResponseException` | Runtime | An answer of another model than the configured one, or one that is too long or too deep. Also a provider that failed in a way without a name |
| `AIP_5703` | `InvalidSemanticResponseException` | Runtime | Your rule refused the answer, or failed on it |
| `AIP_5704` | `InvalidResponsePolicyException` | Configuration | A policy without a name, or with a limit out of its range |
| `AIP_5705` | `BudgetStorageException` | Runtime | The database did not confirm a step of the budget. A later call may succeed |
| `AIP_5706` | `InvalidChatRequestException` | Validation | A prompt or a system text that is not UTF-8 |
| `AIP_5707` | `CorruptRecordException` | Runtime | A row of the budget that cannot be right. A person has to look at it |
| `AIP_5708` | `OpenTransactionException` | Configuration | The connection of the budget is inside a transaction of your application, or its autocommit is off |
| `AIP_5709` | `InvalidChargeAuthorityException` | Configuration | An authority that could never confirm a receipt |
| `AIP_5710` | `InvalidLimitException` | Configuration | A list of open calls was asked for with a limit out of its range, or with a number to skip below zero |
| `AIP_5711` | `ProviderUnavailableException` | Runtime | The provider cannot answer now, and later it may |
| `AIP_5712` | `ProviderRefusedException` | Configuration | The provider refused the key, the address, the model or the request |
| `AIP_5713` | `ProviderTimeoutException` | DeadlineExceeded | No answer came in time. The model may have worked |
| `AIP_5714` | `InvalidProviderSetupException` | Configuration | An address, a key, a model name, a limit or a timeout that cannot work or is not safe |
| `AIP_5715` | `UnusableCompletionException` | Runtime | The response of the provider is not one whole answer |
| `AIP_5716` | `InvalidReservationException` | Configuration | A name or the ceiling of a reservation has another form |
| `AIP_5717` | `InvalidChargeException` | Configuration | A stated charge or its reference cannot be right |

`Configuration` is for you: the code or the set-up is wrong. `Validation` is for whoever wrote the text. With `Runtime`
the model, the provider or the database did not do what was asked, and `DeadlineExceeded` is the same for a lack of
time. The families are those of [kariricode/exception](https://github.com/KaririCode-PHP/exception), and `PlatformCode`
holds the codes.

A governed call throws only what happens before the call leaves. What happens later is in `$governed->failure`, and the
ceiling stays reserved until the cost is confirmed.

## Conformance

| Standard | |
|---|---|
| [KaririCode Specification](https://github.com/KaririCode-PHP/specification) | 4.12.0. The [quality record](docs/quality/QD-V4120-COMPLIANCE.md) has the measured value of each gate |
| ARFA 1.3 | Level 1. [KC-AI-010](docs/spec/KC-AI-010.md#arfa-13) says where each principle is |
| OWASP ASVS 5.0 | Level 2. [SECURITY.md](SECURITY.md#asvs-50) has a place for each requirement of levels 1 and 2: its tests, or the reason why it is yours or does not apply |

The requirements of the library itself are in [KC-AI-010](docs/spec/KC-AI-010.md), and
[tests/traceability.csv](tests/traceability.csv) names the test behind each of them.

## Compatibility

Releases follow [Semantic Versioning](https://semver.org/). Before 1.0 a minor release may change the API, and the
changelog says how to upgrade. `composer require` writes `^0.1.0`, which takes no other minor release by itself.

| Tier | What | Promise |
|---|---|---|
| `@experimental` | Every type that this page names, and the tables in `resources/database/` | A minor release may change them |
| `@internal` | The other types, and the members with that mark | None. Do not use them |

The numbers of the error codes keep their meaning. The texts of exceptions and the speed are no part of the promise.
[ADR-009](docs/adr/ADR-009-no-stable-type-yet.md) is the decision.

PHP 8.4 and 8.5 are tested, with PostgreSQL 17, MySQL 8.4, MariaDB 10.11 and 11.4, and SQLite 3.

## Development

The tools come from [KaririCode DevKit](https://github.com/KaririCode-PHP/devkit) (`kcode`), in the release that the
[workflow](.github/workflows/ci.yml) names.

```bash
composer install
kcode init
composer check       # style, analysis, complexity, all suites, mutation, documents
composer security    # advisories, secrets and the tests of the refusals
```

[CONTRIBUTING.md](CONTRIBUTING.md) has the setup, the gates and the rules. Two tools show more than the suites can:

- `bash tools/ci/prove-budget-on.sh mysql mysql:8.4` lets 4 and then 16 processes compete for one account, on a server
  in a container. It takes `pgsql` and `mariadb` as well, and `php tools/prove-budget.php sqlite` needs no container.
- `php tools/ask-a-model.php http://127.0.0.1:11434/v1 qwen2.5-coder:7b` asks a real model through the whole library,
  and says for each call whether it ended as it must. Run it when you connect a new server.

## Documentation

- [Govern the cost of a model call](docs/how-to/govern-a-model-call.md): from the reservation to the bill
- [Run the budget](docs/how-to/run-the-budget.md): accounts, bills that come later, and calls of a process that died
- [How the budget counts](docs/explanation/accounting.md): the states of a reservation and the sums behind a refusal
- [KC-AI-010](docs/spec/KC-AI-010.md): what the library must do, and the tests that show it
- Decisions: [the chat boundary](docs/adr/ADR-004-p1-bounded-chat.md),
  [reservations and attempts](docs/adr/ADR-005-reservation-attempt-cardinality.md),
  [the governed call and its evidence](docs/adr/ADR-006-governed-inference-execution.md),
  [the scope of 0.1.0](docs/adr/ADR-007-scope-of-the-first-release.md),
  [one bounded request for each call](docs/adr/ADR-008-one-bounded-request-per-call.md),
  [what a version promises](docs/adr/ADR-009-no-stable-type-yet.md)
- The four AI libraries: [who owns what](docs/architecture/PORTFOLIO.md) and
  [the rules that they share](docs/architecture/INVARIANTS.md)

The documentation of each public type is in its source file, with an example that runs.

## Security

[SECURITY.md](SECURITY.md) has the threat model and says how to report a vulnerability in private. Do not open a public
issue for one.

## Contributing

[CONTRIBUTING.md](CONTRIBUTING.md) has the setup and the rules. Questions and ideas are welcome as
[issues](https://github.com/KaririCode-PHP/ai-platform/issues). A pull request has to pass `composer check`.

## Changelog

[CHANGELOG.md](CHANGELOG.md)

## License

[MIT](LICENSE) © Walmir Silva / KaririCode Framework
