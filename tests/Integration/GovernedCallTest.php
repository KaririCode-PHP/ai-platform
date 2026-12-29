<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Integration;

use KaririCode\AI\Platform\Contract\ChargeAuthority;
use KaririCode\AI\Platform\Contract\ChatProvider;
use KaririCode\AI\Platform\Contract\SemanticRule;
use KaririCode\AI\Platform\Core\BoundedChatModel;
use KaririCode\AI\Platform\Core\ChargeReceiptJson;
use KaririCode\AI\Platform\Core\GovernedInferenceExecutor;
use KaririCode\AI\Platform\Enum\BudgetDecision;
use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Enum\ProviderOutcome;
use KaririCode\AI\Platform\Enum\SettlementStatus;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\AI\Platform\Exception\InvalidStructuredResponseException;
use KaririCode\AI\Platform\Integration\Database\DatabaseBudgetStore;
use KaririCode\AI\Platform\Integration\Database\DatabaseChargeAuthority;
use KaririCode\AI\Platform\Tests\Double\FixedChargeAuthority;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\BudgetScope;
use KaririCode\AI\Platform\ValueObject\CapabilitySet;
use KaririCode\AI\Platform\ValueObject\ChargeReceipt;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\ProviderResponse;
use KaririCode\AI\Platform\ValueObject\RequestDigest;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\ReservationKey;
use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
use KaririCode\AI\Platform\ValueObject\StringSchema;
use KaririCode\AI\Platform\ValueObject\WithheldAnswer;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\ValueObject\ConnectionParams;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** A call from the question to its bill: the real gates, the real tables, and a provider that answers from memory. */
final class GovernedCallTest extends TestCase
{
    private Connection $db;
    private string $body = '{"status":"unpaid"}';
    private int $modelCalls = 0;
    /** @var non-empty-string */
    private string $secret;
    private DatabaseChargeAuthority $bills;

    #[\Override]
    protected function setUp(): void
    {
        $this->db = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
        foreach (['budget', 'charge-receipts'] as $name) {
            $sql = file_get_contents(\dirname(__DIR__, 2) . '/resources/database/' . $name . '.sql');
            self::assertIsString($sql);
            $this->db->executeStatement($sql);
        }
        $this->db->executeStatement("INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros) VALUES ('acme', 'USD', '2026-12', 5000)");
        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);
        $this->bills = new DatabaseChargeAuthority(connection: $this->db, source: 'billing', publicKey: sodium_crypto_sign_publickey($pair));
    }

    #[Test]
    public function theAnswerComesOutWhenItsSignedBillArrives(): void
    {
        $executor = $this->executor($this->bills);
        $governed = $executor->execute('acme', self::reservation(), self::request());
        self::assertSame(SettlementStatus::HeldUnknown, $governed->status);
        self::assertNull($governed->result);
        self::assertSame([0, 5000], $this->balance());

        $this->bill(1_200);
        $governed = $executor->settle('acme', self::withheld($governed->withheld));
        self::assertSame(SettlementStatus::Committed, $governed->status);
        self::assertSame('unpaid', $governed->result?->value?->fields['status']);
        self::assertSame(1_200, $governed->actualMicros);
        self::assertSame([1_200, 0], $this->balance());
        self::assertSame(1, $this->modelCalls);
    }

    #[Test]
    #[Group('fail-closed')]
    public function aSecondWorkerWithTheSameReservationCallsNoModel(): void
    {
        $this->executor($this->bills)->execute('acme', self::reservation(), self::request());

        $second = $this->executor($this->bills)->execute('acme', self::reservation(), self::request());

        self::assertSame(SettlementStatus::NotDispatched, $second->status);
        self::assertSame(BudgetDecision::Replay, $second->decision);
        self::assertSame(1, $this->modelCalls);
        self::assertSame([0, 5000], $this->balance());
    }

    #[Test]
    #[Group('fail-closed')]
    public function aReservationDoesNotServeAnotherQuestion(): void
    {
        $executor = $this->executor($this->bills);
        $executor->execute('acme', self::reservation(), self::request());
        self::assertSame(
            RequestDigest::of(self::request())->value,
            $this->db->executeQuery('SELECT request_digest FROM kc_ai_reservation')->fetchOne(),
        );

        $other = $executor->execute('acme', self::reservation(), self::request('Is invoice 43 paid?'));

        self::assertSame(SettlementStatus::NotDispatched, $other->status);
        self::assertSame(BudgetDecision::Conflict, $other->decision);
        self::assertNull($other->withheld);
        self::assertSame(1, $this->modelCalls);
        self::assertSame([0, 5000], $this->balance());
    }

    /** The row is stored, but the process never learns of it. Then nobody can tell who made the call. */
    #[Test]
    #[Group('fail-closed')]
    public function aReservationWhoseConfirmationWasLostLeadsToNoCall(): void
    {
        $silent = self::createStub(Connection::class);
        $silent->method('isTransactionActive')->willReturn(false);
        $silent->method('transactional')->willReturnCallback(function (callable $work): never {
            $this->db->transactional($work);
            throw new \RuntimeException('The connection broke at the commit.');
        });

        try {
            $this->executor($this->bills, $silent)->execute('acme', self::reservation(), self::request());
            self::fail('Expected the failure of the store.');
        } catch (BudgetStorageException) {
            self::assertSame([0, 5000], $this->balance());
        }
        $again = $this->executor($this->bills)->execute('acme', self::reservation(), self::request());

        self::assertSame(SettlementStatus::NotDispatched, $again->status);
        self::assertSame(BudgetDecision::Replay, $again->decision);
        self::assertSame(0, $this->modelCalls);
        self::assertSame([0, 5000], $this->balance());
    }

    #[Test]
    #[Group('fail-closed')]
    public function aDatabaseThatFailsAfterTheCallLosesNeitherTheCeilingNorTheAnswer(): void
    {
        $this->db->executeStatement("CREATE TRIGGER fail_hold BEFORE UPDATE OF state ON kc_ai_reservation BEGIN SELECT RAISE(ABORT, 'no disk'); END");
        $executor = $this->executor(new FixedChargeAuthority(BudgetEntry::commit(self::reservation(), 1_200)));

        $governed = $executor->execute('acme', self::reservation(), self::request());
        self::assertSame(SettlementStatus::SettlementUnconfirmed, $governed->status);
        self::assertNull($governed->result);
        self::assertSame('reserved', $this->db->executeQuery('SELECT state FROM kc_ai_reservation')->fetchOne());
        self::assertSame([0, 5000], $this->balance());

        $this->db->executeStatement('DROP TRIGGER fail_hold');
        $governed = $executor->settle('acme', self::withheld($governed->withheld));
        self::assertSame(SettlementStatus::Committed, $governed->status);
        self::assertSame('unpaid', $governed->result?->value?->fields['status']);
        self::assertSame(1, $this->modelCalls);
    }

    #[Test]
    public function aCallThatAnotherProcessHasSettledGivesItsAnswerOut(): void
    {
        $silent = $this->executor(new FixedChargeAuthority(null));
        $governed = $silent->execute('acme', self::reservation(), self::request());

        // The billing process books the charge. This process has no evidence of its own.
        $this->bill(1_200);
        $this->store($this->db)->settle('acme', self::reservation(), $this->bills);

        $governed = $silent->settle('acme', self::withheld($governed->withheld));
        self::assertSame(SettlementStatus::Committed, $governed->status);
        self::assertSame(1_200, $governed->actualMicros);
    }

    #[Test]
    #[Group('fail-closed')]
    public function anotherTenantCannotTakeTheAnswer(): void
    {
        $executor = $this->executor($this->bills);
        $governed = $executor->execute('acme', self::reservation(), self::request());
        $this->bill(1_200);

        $stolen = $executor->settle('globex', self::withheld($governed->withheld));

        self::assertSame(SettlementStatus::SettlementUnconfirmed, $stolen->status);
        self::assertSame(BudgetDecision::Denied, $stolen->decision);
        self::assertNull($stolen->result);
        self::assertSame([0, 5000], $this->balance());
    }

    #[Test]
    public function anAnswerThatFailsAGateIsPaidAndNotUsed(): void
    {
        $this->body = '{"status":42}';
        $free = new FixedChargeAuthority(BudgetEntry::commit(self::reservation(), 0));

        $governed = $this->executor($free)->execute('acme', self::reservation(), self::request());

        self::assertSame(SettlementStatus::CommittedRejected, $governed->status);
        self::assertInstanceOf(InvalidStructuredResponseException::class, $governed->failure);
        self::assertSame(0, $governed->actualMicros);
        self::assertSame([0, 0], $this->balance());
    }

    private function executor(ChargeAuthority $authority, ?Connection $connection = null): GovernedInferenceExecutor
    {
        $provider = self::createStub(ChatProvider::class);
        $provider->method('capabilities')->willReturn(new CapabilitySet(ChatCapability::StructuredResponse));
        $provider->method('complete')->willReturnCallback(function (): ProviderResponse {
            ++$this->modelCalls;

            return new ProviderResponse(provider: 'demo', revision: '1', outcome: ProviderOutcome::Completed, body: $this->body);
        });
        $rule = self::createStub(SemanticRule::class);
        $rule->method('accepts')->willReturn(true);
        $policy = new ResponsePolicy(provider: 'demo', revision: '1', maxBytes: 4_096, maxDepth: 8);

        return new GovernedInferenceExecutor(
            model: new BoundedChatModel(provider: $provider, policy: $policy, semantics: $rule),
            store: $this->store($connection ?? $this->db),
            authority: $authority,
        );
    }

    private function store(Connection $connection): DatabaseBudgetStore
    {
        return new DatabaseBudgetStore($connection, static fn(): \DateTimeImmutable => new \DateTimeImmutable());
    }

    /** What the billing process does when it finds the record of the call. */
    private function bill(int $micros): void
    {
        $entry = BudgetEntry::commit(self::reservation(), $micros);
        self::assertNotNull($entry);
        $receipt = ChargeReceipt::forEntry($entry, 'bill-42');
        self::assertNotNull($receipt);
        self::assertSame(BudgetDecision::Apply, $this->bills->record('acme', $receipt, sodium_crypto_sign_detached(ChargeReceiptJson::write($receipt, 'billing'), $this->secret)));
    }

    private static function withheld(?WithheldAnswer $withheld): WithheldAnswer
    {
        self::assertNotNull($withheld);

        return $withheld;
    }

    /** @return array<int, mixed>|false */
    private function balance(): array|false
    {
        return $this->db->executeQuery("SELECT admission_spent, reserved_micros FROM kc_ai_budget WHERE tenant_id = 'acme'")->fetchNumeric();
    }

    private static function request(string $prompt = 'Is invoice 42 paid?'): ChatRequest
    {
        return new ChatRequest(prompt: $prompt, capability: ChatCapability::StructuredResponse, schema: new ObjectSchema(['status' => new StringSchema(1, 16)]));
    }

    private static function reservation(): Reservation
    {
        $reservation = Reservation::create(
            scope: new BudgetScope(tenant: 'acme', currency: 'USD', priceRevision: '2026-12'),
            key: new ReservationKey(id: 'question-7-attempt-1', invocation: 'question-7', attempt: 'attempt-1'),
            ceiling: 5_000,
        );
        self::assertNotNull($reservation);

        return $reservation;
    }
}
