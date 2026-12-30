# Security Policy: kariricode/ai-platform

Part of the KaririCode Framework. Security baseline: OWASP ASVS 5.0, level 2 (`extra.kariricode.asvs` in
`composer.json`), with three requirements of level 3 for a text that two programs read (V1.5.3) and for calls at the same
time (V15.4.2, V15.4.3). The isolation of tenants is of level 2 (V8.4.1). Its neighbours of level 3 are about rights that
change (V8.3.2, V8.3.3) and are yours: the library knows no rights, and you name the tenant.
KaririCode Specification V4.12.0 §12, §20–§24 and §32.

## Policy boundaries

This policy covers official KaririCode releases and this repository's published material. An upstream flaw is in scope
even if it was first found in an application. Use invented data in reports. Do not send credentials, customer data or
production dumps.

Application teams check their integrations and operate their own deployments. This policy does not offer incident
response for third-party systems, a fixed service level, or any additional warranty. It does not change the applicable
license, separate written agreements, or rights and obligations under applicable law. This policy is not permission to
test any system.

## Reporting a vulnerability

E-mail [security@kariricode.org](mailto:security@kariricode.org) with a description, the affected version and a minimal
reproduction. Do not open a public issue for a vulnerability.

A model that says something false is no vulnerability of this library. An answer that gets past a gate which had to
refuse it is one, and so is a call that leaves without room in its account.

## Risk-based remediation targets

For supported releases, a confirmed vulnerability in this package, in a runtime dependency or in the tools that build a
release is corrected within these calendar days, counted from the day its severity is confirmed (ASVS 5.0 V15.1.1):

| Priority | Remediation target |
|---|---|
| Critical or actively exploited | Immediate triage; within 7 days |
| High | Within 30 days |
| Medium | Within 90 days |
| Low | Within 180 days |

They are targets, not guarantees. Specification §24.6 applies as well: a report is acknowledged within 7 days and
triaged within 14, in private, and disclosure is coordinated. A stricter deadline of another policy comes first. An
exception records its reason, the mitigation, an owner and an expiry date.

Without a vulnerability, a runtime dependency and a tool that builds a release are updated with the next release, at the
latest after 180 days.

## Supported Versions

| Version | Status |
|---|---|
| 0.1.x | Supported. Experimental: a correction may change the API |

## Threat Model

The library stands between an application and a model that nobody can trust. It protects the decisions that the
application makes with an answer, the money of each tenant, the texts of questions and answers, and the key of the
provider.

Trusted are the code of the application with its schemas and rules, the tenant that it names, its prices and limits, the
authority that confirms a cost, and the database with its administrator. Not trusted are the answer of a model,
everything else that a provider sends, the texts inside of a question, and a receipt until its signature is checked.

```
person ─► your application ─► tenant, reservation, question
                                    │
                                    │  1. reserve the most that it may cost   one transaction, the account is locked
                                    │  2. one request over TLS ──────────────► provider ─► model
                                    │                                                        │
                                    │  3. four gates ◄───────────────────────────────────────┘  not trusted
                                    │     the answer is withheld
                                    │  4. is the cost confirmed? ◄── receipt ◄── billing process, which signs it
                                    ▼
                                  value
```

| Threat | Control in this package | What remains with you | ASVS 5.0 |
|---|---|---|---|
| An answer in another form: a text instead of a number, a field too many, a name twice, thousands of levels | Size and depth are checked before the text is read. The reader refuses a name that occurs twice, also in two spellings, and converts nothing. The schema is closed: no field is missing or added, and every value is between its limits | Narrow limits in the schema and in `ResponsePolicy` | V1.5.3, V2.2.1, V15.3.5 |
| A false answer in the right form, for example because a text in the question told the model what to say | Your `SemanticRule` sees the whole answer and decides last. An answer is data: the library runs nothing and gives no right because of it | Decide about every action yourself. The library cannot see that an answer is false | V2.2.3 |
| An answer that was cut off or refused, and looks complete | The provider has to say that the answer is complete. Otherwise there is no value, and the text is not read | A result without a value is no answer | V2.3.1 |
| Calls at the same time that spend more than the limit together | One transaction locks the account, compares, and reserves the most that the call may cost. The call leaves after that. A sum that does not fit into an integer is refused and not rounded | The ceiling. One that is too low shows only with the bill, and blocks the account then | V1.4.2, V2.3.2, V2.3.4, V15.4.2, V15.4.3 |
| One question that is paid twice, because a queue delivers it again or a worker starts again | A reservation serves one question and is used once, and a question has one open attempt. One call is one request, and nothing is repeated | The same names for the same question | V2.3.4 |
| A charge that somebody invents, to get an answer out or to free money | Only the authority that you chose confirms a cost, never the provider or the answer. A receipt has an Ed25519 signature over the call, the amount and its reference, and the signature is checked each time that the receipt is read | Keep the secret key in the billing process, and let it alone write receipts | V2.2.3, V2.3.1, V11.2.1, V11.2.3, V11.4.1, V11.4.3, V11.6.1 |
| The key of the provider gets out | The key is in one header. It does not go over plain HTTP to another computer, to a server without a valid certificate or to the address of a redirect. No dump, exception or trace shows it | Take it from a secret store (V13.3.1), and use https for every provider outside of your own network, also for one without a key (V12.3.1). An HTTP client that you build yourself has to protect the key itself | V12.3.2, V13.2.4, V14.2.1, V15.3.2, V16.5.1 |
| A question or an answer in a log or on an error page | The message of an exception is a fixed sentence, and the words of a provider are left out. A trace hides the arguments that hold a question or an answer. A `WithheldAnswer` shows nothing and cannot be serialized. The event for your log has names and numbers only | What the database said is the previous exception of a `BudgetStorageException`. It can name a tenant, a reservation or a statement: keep it in your own log | V16.2.5, V16.5.1 |
| A text that changes what stands around it, in a statement or in a message | Every SQL statement is a constant, and every value is a bound parameter. An encoder writes the JSON of a request and of a receipt | Nothing | V1.2.3, V1.2.4 |
| The money or the answer of another tenant | Your application names the tenant in every call, and it has to be the one of the reservation. Every statement names it too, and no answer can change it | Take the tenant from the verified identity | V8.3.1, V8.4.1 |
| A row that somebody or something changed | A row that cannot be right is an exception, never an empty account or a free reservation. A sum is not corrected silently | An account has no signature, so whoever may write to it can raise its limit. [Give each process its rights](docs/how-to/run-the-budget.md#give-each-process-its-rights) | V2.2.3 |
| A call that takes too much time, memory or money | Every request of `ChatCompletionsProvider` has an output limit and a timeout. A body ends at 2 MiB and at 10,000 lists, objects and members, and the headers of a response end at 256 KiB. An answer ends at your limits of size and depth, and a list of open calls at 1,000 | The timeout limits each wait, not the whole call, and `max_execution_time` does not count waiting. A provider that sends a little now and then keeps a process for as long as it likes: end one from outside, with `request_terminate_timeout` of PHP-FPM or `pcntl_alarm()` in a worker. Reading an answer can take 110 times its bytes in memory, and one of 1 MiB more than ten seconds: keep `maxBytes` near what you need. Limit how often one person may ask (V2.4.1) | V15.1.3, V15.2.2 |
| A step that ends half done: the database does not answer, or the process dies during the call | The ceiling is reserved before the call leaves, and each step is one transaction. A later failure keeps the ceiling reserved and gives no answer out. `unresolved()` finds what a dead process left | [A job that settles these calls](docs/how-to/run-the-budget.md#end-the-calls-of-a-process-that-died) | V2.3.3, V16.5.2, V16.5.3 |
| A refusal, a failure or a cost that nobody notices | After each governed call your listener hears which tenant and which reservation it was, how it ended, what it cost and how long it took | Pass a listener, and write these events down with their time. A model without a budget has none: wrap your `ChatModel` | V16.2.1, V16.3.2 |

These are outside of what the library can do:

- **Instructions inside a text.** A letter, a web page or a person can tell the model what to answer. The gates limit
  the form of the answer and do not see the intention. Let no answer decide alone about something that cannot be undone.
- **What a provider learns.** The question, the system text, the schema and the name of the model go to the address that
  you configured. The library adds no name of a tenant, a person or a reservation. Whether a text may go there is for
  you and your provider to settle.
- **How often somebody asks** (V2.4.1). A budget limits the money of a tenant. It does not limit the number of calls or
  the share of one person. Put a rate limit for each person in front of the call.
- **A log.** The library writes none. It tells your listener
  [how each governed call ended](docs/how-to/govern-a-model-call.md#watch-the-calls), and what is kept is your decision.

## ASVS 5.0

The controls above map to these tests. A conformance test checks that each of them exists, and that every requirement in
the last column above is here.

| Requirement | Control | Tests |
|---|---|---|
| V1.2.3 | JSON from an encoder | `ChatCompletionsProviderTest::aQuotationMarkInAQuestionStaysInItsText`, `ChargeReceiptJsonTest::theLargestAmountIsNotRoundedAndLettersAreNotEscaped` |
| V1.2.4 | Constant statements, bound values | `CodingRulesTest::everySqlStatementIsAConstantText`, `BoundValuesTest::everyStatementIsAFixedTextAndEachValueIsBoundAsWhatItIs` |
| V1.4.2 | Amounts that do not fit into an integer | `BudgetLedgerTest::admissionUsesRemainingHeadroomWithoutOverflow`, `DatabaseBudgetStoreTest::chargesThatDoNotFitIntoAnIntegerTogetherExceedEveryLimit`, `DatabaseBudgetStoreTest::overrunBlocksNewCallsWithoutLosingLaterCharges`, `DatabaseChargeAuthorityTest::maximumChargeIsNotRounded` |
| V1.5.3 | One meaning of a JSON text | `StructuredResponseDecoderTest::everySharedAnswerGetsTheVerdictOfTheOtherReader`, `SerializerBoundaryTest::oneNameInTwoSpellingsIsADuplicate`, `SerializerBoundaryTest::anEscapedNameIsTheNameThatItSpells`, `ResponsePolicyTest::onlyRealNestingCountsAsDepth` |
| V2.2.1, V15.3.5 | The form of answers, schemas, names and amounts | `StructuredResponseDecoderTest::aFailureNamesTheRuleThatTheAnswerBreaks`, `StructuredResponseDecoderTest::everySharedAnswerGetsTheVerdictOfTheOtherReader`, `BoundedChatModelTest::allIndependentCasesReachOnlyTheirExpectedGate`, `SchemaDefinitionTest::aDefinitionIsRefusedWithTheRuleThatItBreaks`, `SchemaDefinitionTest::aFieldWithAnotherNameIsRefusedAtEveryLevel`, `ReservationTest::anIdOfAnotherFormIsRefused`, `ReservationTest::aNameOfAnotherFormIsRefusedAndTheFailureSaysWhichOne`, `BudgetEntryTest::aChargeIsAWholeNumberOfMicroUnits` |
| V2.2.3 | Values that belong together: answers, rows and receipts | `BoundedChatModelTest::allIndependentCasesReachOnlyTheirExpectedGate`, `StoredBudgetTest::malformedPersistedRowsAreRejected`, `DatabaseBudgetStoreTest::aRowThatCannotBeRightIsAFailureAndNotAnOpenReservation`, `DatabaseBudgetStoreTest::aSumThatDoesNotCountAReservationIsNotCorrectedSilently`, `DatabaseChargeAuthorityTest::aChangedRowConfirmsNothing`, `DatabaseChargeAuthorityTest::anotherSourceOrAnotherKeyConfirmsNothing`, `DatabaseChargeAuthorityTest::aReceiptOfZeroIsNeitherAReleaseNorGoodForAnotherCall` |
| V2.3.1 | The order of the gates and of the steps of a call | `ResponsePrecedenceTest::anotherRevisionCountsBeforeARefusalAndBeforeBrokenJson`, `BoundedChatModelTest::transportBoundsPrecedeTerminalStatus`, `BoundedChatModelTest::refusalAndIncompleteDoNotParseOrExposeBody`, `GovernedInferenceExecutorTest::withoutAReservationNoModelIsCalled`, `GovernedInferenceExecutorTest::withoutEvidenceTheAnswerIsWithheld`, `WithheldAnswerTest::onlyAConfirmedCostOfTheSameCallGivesTheAnswer`, `DatabaseChargeAuthorityTest::aSignedReleaseWaitsUntilTheCallIsOver` |
| V2.3.2 | The limits of an account and of a question | `DatabaseBudgetStoreTest::theLimitOfAnInvocationCountsWhatItsEarlierAttemptsCost`, `DatabaseBudgetStoreTest::overrunBlocksNewCallsWithoutLosingLaterCharges`, `DatabaseBudgetStoreTest::blockedAccountRefusesEvenFreeDispatch`, `AccountStatementsTest::aLimitBelowWhatIsSpentAndReservedIsRefused` |
| V2.3.3, V16.5.2, V16.5.3 | Whole steps, and failures that keep the money counted | `DatabaseBudgetStoreTest::failedAccountWriteRollsBackTheReservationAndKeepsTheCauseApart`, `DatabaseBudgetStoreTest::aWriteThatTheDatabaseDidNotKeepIsAFailureAndUndoesTheRest`, `DatabaseBudgetStoreTest::anOpenTransactionOfTheCallerIsRefusedAndLeftAlone`, `GovernedCallTest::aReservationWhoseConfirmationWasLostLeadsToNoCall`, `GovernedCallTest::aDatabaseThatFailsAfterTheCallLosesNeitherTheCeilingNorTheAnswer`, `GovernedInferenceExecutorTest::whateverTheModelThrowsTheCeilingIsHeld`, `DatabaseChargeAuthorityTest::aDatabaseThatFailsIsNotAMissingReceipt`, `CrashRecoveryTest::aChargeSettlesTheCallOfADeadProcess` |
| V2.3.4, V15.4.2, V15.4.3 | Processes at the same time | `DatabaseBudgetStoreTest::aSecondAttemptWaitsForEvidenceAboutTheFirst`, `DatabaseBudgetStoreTest::nonUniqueAccountLockCannotAuthorizeAWrite`, `GovernedCallTest::aSecondWorkerWithTheSameReservationCallsNoModel`. CI also runs `tools/prove-budget.php` with 4 and 16 processes on every database |
| V15.1.3, V15.2.2 | The number, the time and the size of requests | `ChatCompletionsProviderTest::anAnswerIsUsedAfterOneRequestOnly`, `ChatCompletionsProviderTest::theRequestWaitsAsLongAsTheApplicationSaid`, `ChatCompletionsProviderTest::theLimitGoesOutUnderTheNameThatTheApplicationChose`, `ChatCompletionsProviderTest::aBodyIsMeasuredHereToo`, `ChatCompletionsProviderTest::aBodyWithTooManyPartsIsNotDecoded`, `BoundedChatModelTest::byteAndDepthBoundsAreInclusiveAndQuotedBracesAreNotDepth`, `BoundedChatModelTest::transportBoundsPrecedeTerminalStatus`, `DatabaseBudgetStoreTest::aListWithoutAnEndIsRefused` |
| V8.3.1, V8.4.1 | One tenant for each call | `CodingRulesTest::everySqlStatementNamesTheTenant`, `DatabaseBudgetStoreTest::anotherTenantAndAnUnknownAccountReserveNothing`, `GovernedCallTest::anotherTenantCannotTakeTheAnswer`, `BudgetLedgerTest::reservationBindingIsStrictAndTenantScoped` |
| V11.2.1, V11.2.3, V11.4.1, V11.4.3, V11.6.1 | Ed25519 of libsodium and SHA-256 | `DatabaseChargeAuthorityTest::aReceiptSignedOutsideOfPhpIsAccepted`, `DatabaseChargeAuthorityTest::anotherSourceOrAnotherKeyConfirmsNothing`, `DatabaseChargeAuthorityTest::aChangedRowConfirmsNothing`, `RequestDigestTest::anotherProgramComputesTheSameDigest` |
| V12.3.2, V13.2.4 | A checked certificate, and one address | `ChatCompletionsTest::aServerThatNobodyVouchesForGetsNeitherTheKeyNorTheQuestion`, `ChatCompletionsTest::aRemoteServiceGetsOneRequestAndEveryEndHasItsName` |
| V14.2.1, V15.3.2 | Where the key goes | `ChatCompletionsEndpointTest::aKeyDoesNotGoOverPlainHttpToAnotherComputer`, `ChatCompletionsTest::aServerThatNobodyVouchesForGetsNeitherTheKeyNorTheQuestion`, `ChatCompletionsTest::aRemoteServiceGetsOneRequestAndEveryEndHasItsName`, `ChatCompletionsProviderTest::aStatusSaysWhoHasToAct` |
| V16.2.1, V16.3.2 | Refusals and costs that can be recorded | `GovernedInferenceExecutorTest::theListenerHearsHowACallEnded`, `GovernedInferenceExecutorTest::theListenerHearsOfALaterSettlementTooAndTheTimeIsThatOfTheCall`, `GovernedInferenceExecutorTest::aListenerThatFailsChangesNothing` |
| V16.2.5, V16.5.1 | What failures, dumps, traces and events show | `ExceptionShapeTest::everyRuleHasItsOwnSentence`, `ChatCompletionsProviderTest::aFailureOfTheClientGetsItsNameAndLosesTheRequest`, `ChatCompletionsEndpointTest::nothingThatShowsTheEndpointOrItsClientShowsTheKey`, `ChatCompletionsEndpointTest::aKeyThatNoHeaderCanCarryIsRefusedAndNotRepeated`, `ChatCompletionsEndpointTest::aClientWithAKeyCannotBeWrittenAway`, `BoundedChatModelTest::providerFailureIsFixedAndDoesNotChainUntrustedDiagnostic`, `BoundedChatModelTest::semanticFaultDoesNotExposeUntrustedException`, `WithheldAnswerTest::nothingThatShowsAnObjectShowsTheAnswer`, `WithheldAnswerTest::itCannotBeWrittenAway`, `GovernedInferenceExecutorTest::theListenerIsToldNoText` |

The refusals among them are in the group `fail-closed`, which `composer security` runs on its own.

### The other requirements of levels 1 and 2

Every requirement of levels 1 and 2 is in the table above or in this one. `AsvsMapTest` finds one that is missing or in
both.

| Requirements | Where they belong |
|---|---|
| V15.1.1, V15.1.2, V15.2.1 | In this document and in CI: [the times for a correction](#risk-based-remediation-targets), the inventory and the audits of the [supply chain](#supply-chain) |
| V1.1, V1.2.1, V1.2.2, V1.3.1, V1.3.3–V1.3.5 | Yours: how a text of the model is cleaned and escaped before a page, a header or an address shows it. The library gives it to you as it came |
| V1.3.6, V13.1.1, V13.2.5 | Yours: which systems your servers may reach. The library calls the one address of your configuration, which no question and no answer can change |
| V2.1, V2.2.2 | Yours: the rules for your own data, checked on the server. The rules of the library are in [KC-AI-010](docs/spec/KC-AI-010.md), and it relies on no check of a browser |
| V2.4.1 | Yours: how often somebody may ask. The library limits money and not the number of calls |
| V8.1, V8.2 | Yours: who may ask a model, see an answer or change an account. The library asks nobody who they are |
| V11.1, V11.2.2 | Yours: the inventory and the life of your keys. The library uses Ed25519 for receipts and SHA-256 for digests. Another algorithm is another `ChargeAuthority` |
| V12.1.1, V12.1.2, V12.2, V12.3.1, V12.3.3, V12.3.4 | Yours: TLS on every connection, and the versions, ciphers and certificates that PHP accepts |
| V13.2.1–V13.2.3, V13.3, V13.4 | Yours: the logins of your services, with [the rights that each process needs](docs/how-to/run-the-budget.md#give-each-process-its-rights), the store of your secrets, and the settings of your servers |
| V14.1, V14.2.2–V14.2.4 | Yours: which data a provider may see, and how long an answer is kept. The library stores no question and no answer |
| V15.2.3 | Yours: install with `--no-dev`. The package brings neither its tests nor its tools |
| V15.3.1, V15.3.3, V15.3.4, V15.3.7 | Yours: the fields, the parameters and the caller's address in your own requests and responses |
| V16.1, V16.2.2–V16.2.4, V16.3.1, V16.3.3, V16.3.4, V16.4 | Yours: your log. The library writes none and tells your listener how each governed call ended |
| V1.2.5–V1.2.9, V1.3.2, V1.3.7–V1.3.11 | Not applicable: the library starts no program, runs no text as code, and builds no pattern, format, template, mail, LDAP, XPath, LaTeX, JNDI or memcache text from data |
| V1.4.1, V1.4.3 | Not applicable: PHP manages the memory |
| V1.5.1, V1.5.2 | Not applicable: it reads no XML and no serialized PHP value |
| V3, V14.3, V15.3.6 | Not applicable: it has no page, no cookie and no code for a browser |
| V4, V5 | Not applicable: it answers no HTTP request, and it takes, opens and serves no file |
| V6, V7, V9, V10, V12.1.3 | Not applicable: it has no account, password, session, access token, OAuth role or client certificate. A receipt is signed as well, and gives nobody a right |
| V11.3, V11.4.2, V11.4.4, V11.5.1 | Not applicable: it encrypts nothing, stores no password, derives no key and draws no random value |
| V17 | Not applicable: it has no WebRTC |

## Supply Chain

- Two packages are required. `kariricode/exception` has the families of the exceptions, and `kariricode/serializer` is
  the strict reader of JSON. They bring `kariricode/contract` and nothing else. `kariricode/service-client` (HTTP) and
  `kariricode/database` (SQL) are suggested.
- The library opens no file. Only `ChatCompletionsProvider` opens a network connection, to the address that you
  configured.
- `composer.lock` and the lock of the tools (`devkit.lock`) are committed. The first is resolved from Packagist, with no
  path repository and no quality tool in `require-dev`.
- `composer security` validates the manifest, audits both locks for advisories, scans the tree for secrets and runs the
  tests of the refusals. CI audits both locks in every run, and an abandoned package fails there.
- `composer sbom` writes the inventory of the packages (V15.1.2): a CycloneDX 1.5 document with the runtime, the
  development packages and the tools (`kcode sbom`). CI writes it in every run too.
- The tools are pinned in `devkit.php`. CI installs the kcode release that `.github/workflows/ci.yml` names, after it
  checked the signature of its tag, its SHA-256 and its attestation. Every action is pinned by its full commit SHA, and
  every test database by the digest of its image.
- Release tags are signed by the maintainer (Specification V4.12.0 §32).

## Hardening checklist for applications

- Take the tenant from the verified identity, never from the body of a request or from an answer.
- Let your own authorization decide about every action, as if the author of the text had asked for it.
- [Compute the ceiling](docs/how-to/govern-a-model-call.md#compute-the-ceiling) from the longest question, the output
  limit and the prices of the provider.
- Give the web application, the billing process and whoever opens the accounts
  [a database login each](docs/how-to/run-the-budget.md#give-each-process-its-rights) (V13.2.2).
- Keep the key of the provider in a secret store, and exchange it when somebody may have seen it. Use another key for
  each environment, with a limit at the provider.
- Keep the secret key of the billing process away from the web application.
- Look at every blocked account, at every `AIP_5707` and at every `Conflict`: an amount was higher than planned, a row
  was changed, or two bills name one call.
- Limit how often one person may ask, and how long the text may be.
- Set `zend.exception_ignore_args=On` in production.
- Pass a listener to the executor and write its events down. Leave the question and the answer out of the log.
