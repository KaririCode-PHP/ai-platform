<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Integration;

use KaririCode\AI\Platform\Contract\ChatProvider;
use KaririCode\AI\Platform\Contract\SemanticRule;
use KaririCode\AI\Platform\Core\BoundedChatModel;
use KaririCode\AI\Platform\Core\ChargeReceiptJson;
use KaririCode\AI\Platform\Core\GovernedInferenceExecutor;
use KaririCode\AI\Platform\Enum\BudgetDecision;
use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Integration\Database\DatabaseBudgetStore;
use KaririCode\AI\Platform\Integration\Database\DatabaseChargeAuthority;
use KaririCode\AI\Platform\Tests\Support\Child;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\BudgetScope;
use KaririCode\AI\Platform\ValueObject\CapabilitySet;
use KaririCode\AI\Platform\ValueObject\ChargeReceipt;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\ReservationKey;
use KaririCode\AI\Platform\ValueObject\ResponsePolicy;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\ValueObject\ConnectionParams;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** A process dies while it calls the model, and another one finds and settles what it left (ADR-006, "After a crash"). */
#[Group('fail-closed')]
final class CrashRecoveryTest extends TestCase
{
    private string $database;
    /** The provider writes a line for each request that has reached it. */
    private string $requests;
    /** @var non-empty-string */
    private string $secret;
    private string $publicKey;

    #[\Override]
    protected function setUp(): void
    {
        $this->database = (string) tempnam(sys_get_temp_dir(), 'ai-platform-');
        $this->requests = $this->database . '.requests';
        touch($this->requests);
        $db = $this->connection();
        foreach (['budget', 'charge-receipts'] as $name) {
            $db->executeStatement((string) file_get_contents(\dirname(__DIR__, 2) . "/resources/database/{$name}.sql"));
        }
        $db->executeStatement("INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros) VALUES ('acme', 'USD', '2026-12', 5000)");
        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);
        $this->publicKey = sodium_crypto_sign_publickey($pair);
    }

    #[\Override]
    protected function tearDown(): void
    {
        unlink($this->database);
        unlink($this->requests);
    }

    #[Test]
    public function aChargeSettlesTheCallOfADeadProcess(): void
    {
        Child::runUntilItDies(fn(): mixed => $this->call(function (): never {
            $this->reachTheProvider();
            Child::die();
        }));
        self::assertSame(1, $this->reachedProvider());

        [$store, $authority] = [$this->store(), $this->authority()];
        $left = $store->unresolved('acme', new \DateTimeImmutable('+1 second'), 10);
        self::assertEquals([self::reservation()], $left);
        $charge = BudgetEntry::commit($left[0], 1_200);
        self::assertNotNull($charge);
        $this->bill($charge);

        self::assertEquals($charge, $store->settle('acme', $left[0], $authority));
        self::assertSame([1_200, 0], $this->balance());
        self::assertSame([], $store->unresolved('acme', new \DateTimeImmutable('+1 second'), 10));
        $this->assertThatTheSameJobCallsNoModel();
        self::assertSame(1, $this->reachedProvider());
    }

    #[Test]
    public function aReservationWhoseCallWasNeverMadeIsReleased(): void
    {
        Child::runUntilItDies(fn(): mixed => $this->call(Child::die(...)));

        [$store, $authority] = [$this->store(), $this->authority()];
        $left = $store->unresolved('acme', new \DateTimeImmutable('+1 second'), 10);
        self::assertEquals([self::reservation()], $left);
        $release = BudgetEntry::release($left[0]);
        $this->bill($release);

        // Only somebody who knows that the call is over may free its ceiling.
        self::assertSame(BudgetDecision::Denied, $store->settle('acme', $left[0], $authority));
        self::assertSame([0, 5_000], $this->balance());
        self::assertSame(BudgetDecision::Apply, $store->hold('acme', $left[0]));
        self::assertEquals($release, $store->settle('acme', $left[0], $authority));
        self::assertSame([0, 0], $this->balance());
        self::assertSame([], $store->unresolved('acme', new \DateTimeImmutable('+1 second'), 10));
        $this->assertThatTheSameJobCallsNoModel();
        self::assertSame(0, $this->reachedProvider());
    }

    /** The queue delivers the job once more, because the process that had it is gone. */
    private function assertThatTheSameJobCallsNoModel(): void
    {
        self::assertSame(BudgetDecision::Replay, $this->call($this->reachTheProvider(...)));
    }

    /** @param \Closure(): mixed $provider what happens when the request is sent */
    private function call(\Closure $provider): ?BudgetDecision
    {
        $chat = self::createStub(ChatProvider::class);
        $chat->method('capabilities')->willReturn(new CapabilitySet(ChatCapability::StructuredResponse));
        $chat->method('complete')->willReturnCallback($provider);
        $executor = new GovernedInferenceExecutor(
            model: new BoundedChatModel(
                provider: $chat,
                policy: new ResponsePolicy(provider: 'demo', revision: '1', maxBytes: 4_096, maxDepth: 8),
                semantics: self::createStub(SemanticRule::class),
            ),
            store: $this->store(),
            authority: $this->authority(),
        );

        return $executor->execute('acme', self::reservation(), new ChatRequest('Is invoice 42 paid?', ChatCapability::StructuredResponse, new ObjectSchema([])))->decision;
    }

    private function reachTheProvider(): void
    {
        file_put_contents($this->requests, "request\n", FILE_APPEND);
    }

    private function reachedProvider(): int
    {
        return substr_count((string) file_get_contents($this->requests), "\n");
    }

    /** What the billing process does when it finds the record of the call, or knows that there is none. */
    private function bill(BudgetEntry $evidence): void
    {
        $receipt = ChargeReceipt::forEntry($evidence, 'bill-42');
        self::assertNotNull($receipt);
        $signature = sodium_crypto_sign_detached(ChargeReceiptJson::write($receipt, 'billing'), $this->secret);
        self::assertSame(BudgetDecision::Apply, $this->authority()->record('acme', $receipt, $signature));
    }

    private function store(): DatabaseBudgetStore
    {
        return new DatabaseBudgetStore($this->connection(), static fn(): \DateTimeImmutable => new \DateTimeImmutable());
    }

    private function authority(): DatabaseChargeAuthority
    {
        return new DatabaseChargeAuthority(connection: $this->connection(), source: 'billing', publicKey: $this->publicKey);
    }

    /** A connection of its own each time, because a process may not use the one of its parent. */
    private function connection(): Connection
    {
        return (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite', database: $this->database));
    }

    /** @return array<int, mixed>|false */
    private function balance(): array|false
    {
        return $this->connection()->executeQuery('SELECT admission_spent, reserved_micros FROM kc_ai_budget')->fetchNumeric();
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
