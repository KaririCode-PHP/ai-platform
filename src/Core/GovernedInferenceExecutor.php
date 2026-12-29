<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Core;

use KaririCode\AI\Platform\Contract\BudgetStore;
use KaririCode\AI\Platform\Contract\ChargeAuthority;
use KaririCode\AI\Platform\Contract\ChatModel;
use KaririCode\AI\Platform\Enum\BudgetDecision;
use KaririCode\AI\Platform\Enum\GovernedOperation;
use KaririCode\AI\Platform\Event\GovernedCallFinished;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\AI\Platform\Exception\CorruptRecordException;
use KaririCode\AI\Platform\Exception\OpenTransactionException;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\GovernedResult;
use KaririCode\AI\Platform\ValueObject\RequestDigest;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\WithheldAnswer;

/**
 * Calls a model on the account of a tenant: reserves the ceiling, makes the
 * call, and gives the answer out when its cost is confirmed.
 *
 * The model is called at most once for each reservation, and a reservation is
 * good for one request. After the call has started, everything is a result: an
 * exception of the model, an answer that did not pass a gate, a store that
 * fails.
 *
 * Preconditions: the application has authenticated the tenant and has opened its
 * account. The ceiling covers everything that the provider may bill for the call.
 *
 * Thread-safety: as safe as its model, its store, its authority and its listener.
 *
 * Side effects: execute() writes to the store and calls the model. settle()
 * writes to the store and calls no model. No transaction is open during a call.
 * The listener, if there is one, hears of each call after its end.
 *
 * Example:
 *
 * ```php
 * use Composer\InstalledVersions;
 * use KaririCode\AI\Platform\Contract\ChargeAuthority;
 * use KaririCode\AI\Platform\Contract\ChatModel;
 * use KaririCode\AI\Platform\Core\GovernedInferenceExecutor;
 * use KaririCode\AI\Platform\Enum\ChatCapability;
 * use KaririCode\AI\Platform\Enum\ChatStatus;
 * use KaririCode\AI\Platform\Enum\SettlementStatus;
 * use KaririCode\AI\Platform\Integration\Database\DatabaseBudgetStore;
 * use KaririCode\AI\Platform\ValueObject\BudgetEntry;
 * use KaririCode\AI\Platform\ValueObject\BudgetScope;
 * use KaririCode\AI\Platform\ValueObject\ChatRequest;
 * use KaririCode\AI\Platform\ValueObject\ChatResult;
 * use KaririCode\AI\Platform\ValueObject\IntegerSchema;
 * use KaririCode\AI\Platform\ValueObject\ObjectSchema;
 * use KaririCode\AI\Platform\ValueObject\Reservation;
 * use KaririCode\AI\Platform\ValueObject\ReservationKey;
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $db = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
 * $tables = InstalledVersions::getInstallPath('kariricode/ai-platform') . '/resources/database/budget.sql';
 * $db->executeStatement((string) file_get_contents($tables));
 * $db->executeStatement("INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros)
 *     VALUES ('acme', 'USD', '2026-12', 1000000)");
 *
 * $model = new class implements ChatModel {   // an application uses a BoundedChatModel
 *     public function chat(ChatRequest $request): ChatResult
 *     {
 *         return ChatResult::refused();
 *     }
 * };
 * $bill = new class implements ChargeAuthority {
 *     public ?int $micros = null;             // not known until the provider says it
 *     public function confirmed(Reservation $reservation): ?BudgetEntry
 *     {
 *         return $this->micros === null ? null : BudgetEntry::commit($reservation, $this->micros);
 *     }
 * };
 * $store = new DatabaseBudgetStore($db, static fn() => new DateTimeImmutable());
 * $executor = new GovernedInferenceExecutor($model, $store, $bill);
 * $reservation = new Reservation(new BudgetScope('acme', 'USD', '2026-12'),
 *     new ReservationKey('question-7-attempt-1', 'question-7', 'attempt-1'), 5_000);
 *
 * $governed = $executor->execute('acme', $reservation, new ChatRequest('Is invoice 42 paid?',
 *     ChatCapability::StructuredResponse, new ObjectSchema(['invoice' => new IntegerSchema(1, 999)])));
 * assert($governed->status === SettlementStatus::HeldUnknown && $governed->withheld !== null);
 *
 * $bill->micros = 1_200;                      // the bill has arrived
 * $governed = $executor->settle('acme', $governed->withheld);
 * assert($governed->result?->status === ChatStatus::Refused && $governed->actualMicros === 1_200);
 * ```
 *
 * References: KC-AI-010-R06, R09, R10, R14; ADR-005, ADR-006.
 *
 * @experimental
 */
final readonly class GovernedInferenceExecutor
{
    /** @param (\Closure(object): void)|null $listener gets a GovernedCallFinished after each call, for example your dispatcher */
    public function __construct(
        private ChatModel $model,
        private BudgetStore $store,
        private ChargeAuthority $authority,
        private ?\Closure $listener = null,
    ) {}

    /**
     * Makes the call, if the account has room for its ceiling.
     *
     * @phpstan-impure
     *
     * @throws BudgetStorageException the reservation could not be confirmed, and nothing was sent
     * @throws CorruptRecordException a row of the account cannot be right, and nothing was sent
     * @throws OpenTransactionException the connection of the store has an open transaction, and nothing was sent
     */
    public function execute(string $authenticatedTenant, Reservation $reservation, #[\SensitiveParameter] ChatRequest $request): GovernedResult
    {
        return $this->observed(
            operation: GovernedOperation::Execute,
            tenant: $authenticatedTenant,
            reservation: $reservation,
            call: fn(): GovernedResult => $this->call(tenant: $authenticatedTenant, reservation: $reservation, request: $request),
        );
    }

    /**
     * Asks again what a call cost, and gives its answer out if that is confirmed
     * now. Otherwise the result holds the same withheld answer once more.
     *
     * @phpstan-impure
     */
    public function settle(string $authenticatedTenant, WithheldAnswer $withheld): GovernedResult
    {
        return $this->observed(
            operation: GovernedOperation::Settle,
            tenant: $authenticatedTenant,
            reservation: $withheld->reservation,
            call: fn(): GovernedResult => $this->account(tenant: $authenticatedTenant, reservation: $withheld->reservation, withheld: $withheld, failure: null),
        );
    }

    /** @param \Closure(): GovernedResult $call holds the question or the answer */
    private function observed(GovernedOperation $operation, string $tenant, Reservation $reservation, #[\SensitiveParameter] \Closure $call): GovernedResult
    {
        $start = hrtime(true);
        $result = $failure = null;

        try {
            return $result = $call();
        } catch (\Throwable $failure) {
            throw $failure;
        } finally {
            $this->tell(new GovernedCallFinished(
                operation: $operation,
                tenantId: $tenant,
                reservation: $reservation,
                status: $result?->status,
                decision: $result?->decision,
                actualMicros: $result?->actualMicros,
                nanoseconds: hrtime(true) - $start,
                failureClass: null === ($failure ??= $result?->failure) ? null : $failure::class,
            ));
        }
    }

    private function tell(GovernedCallFinished $event): void
    {
        try {
            $this->listener?->__invoke($event);
        } catch (\Throwable) {
            // The call is over and paid for. A log that cannot be written must not take its answer away.
        }
    }

    private function call(string $tenant, Reservation $reservation, #[\SensitiveParameter] ChatRequest $request): GovernedResult
    {
        $decision = $this->store->reserve(authenticatedTenant: $tenant, reservation: $reservation, request: RequestDigest::of($request));
        if (BudgetDecision::Apply !== $decision) {
            return GovernedResult::notDispatched($decision);
        }

        $withheld = null;
        $failure = null;

        try {
            $withheld = new WithheldAnswer($reservation, $this->model->chat($request));
        } catch (\Throwable $error) {
            $failure = $error;
        }

        return $this->account(tenant: $tenant, reservation: $reservation, withheld: $withheld, failure: $failure);
    }

    private function account(string $tenant, Reservation $reservation, ?WithheldAnswer $withheld, ?\Throwable $failure): GovernedResult
    {
        try {
            $held = $this->store->hold($tenant, $reservation);
        } catch (\Throwable $error) {
            return GovernedResult::settlementUnconfirmed(decision: null, withheld: $withheld, failure: $failure ?? $error);
        }

        try {
            $settled = $this->store->settle(authenticatedTenant: $tenant, reservation: $reservation, authority: $this->authority);
        } catch (BudgetStorageException|CorruptRecordException $error) {
            return GovernedResult::settlementUnconfirmed(decision: null, withheld: $withheld, failure: $failure ?? $error);
        } catch (\Throwable $error) {
            // The authority has no answer today, so what was held stays held.
            $settled = BudgetEntry::hold($reservation);
            $failure ??= $error;
        }

        if ($settled instanceof BudgetEntry && self::isKnown($settled, $held)) {
            return GovernedResult::accounted(entry: $settled, withheld: $withheld, failure: $failure);
        }

        return GovernedResult::settlementUnconfirmed(decision: $settled instanceof BudgetDecision ? $settled : $held, withheld: $withheld, failure: $failure);
    }

    /** A refused hold matters only while the reservation is open: another process may have settled it. */
    private static function isKnown(BudgetEntry $entry, BudgetDecision $held): bool
    {
        return $entry->isFinal() || BudgetDecision::Apply === $held || BudgetDecision::Replay === $held;
    }
}
