<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Integration;

use KaririCode\AI\Platform\Core\ChargeReceiptJson;
use KaririCode\AI\Platform\Enum\BudgetDecision;
use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\AI\Platform\Exception\InvalidChargeAuthorityException;
use KaririCode\AI\Platform\Exception\OpenTransactionException;
use KaririCode\AI\Platform\Integration\Database\DatabaseBudgetStore;
use KaririCode\AI\Platform\Integration\Database\DatabaseChargeAuthority;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\BudgetScope;
use KaririCode\AI\Platform\ValueObject\ChargeReceipt;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\RequestDigest;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\ReservationKey;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Core\Cache\CachedResult;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\Exception\ConnectionException;
use KaririCode\Database\Exception\DatabaseException;
use KaririCode\Database\ValueObject\ConnectionParams;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class DatabaseChargeAuthorityTest extends TestCase
{
    private const string SOURCE = 'billing/account-1';
    private Connection $db;
    private DatabaseBudgetStore $store;
    private DatabaseChargeAuthority $authority;
    private string $publicKey;
    /** @var non-empty-string */
    private string $secret;

    #[\Override]
    protected function setUp(): void
    {
        $this->db = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
        foreach (['budget', 'charge-receipts'] as $name) {
            $sql = file_get_contents(\dirname(__DIR__, 2) . '/resources/database/' . $name . '.sql');
            self::assertIsString($sql);
            $this->db->executeStatement($sql);
        }
        $this->db->executeStatement("INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros) VALUES ('acme', 'USD', 'one', 100), ('globex', 'USD', 'one', 100)");
        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);
        $this->publicKey = sodium_crypto_sign_publickey($pair);
        $this->authority = $this->authority();
        $this->store = new DatabaseBudgetStore($this->db, static fn(): \DateTimeImmutable => new \DateTimeImmutable());
    }

    #[Test]
    public function aReceiptSignedOutsideOfPhpIsAccepted(): void
    {
        // Python wrote the sorted, compact JSON. OpenSSL signed exactly these bytes.
        $message = '{"actual_micros":"41","attempt":"attempt-1","ceiling_micros":"40","currency":"USD","invocation":"call-1","outcome":"committed","price_revision":"one","purpose":"kariricode.ai.charge.v1","receipt":"receipt-42","reservation":"reservation-of-1","source":"billing/account-1","tenant":"acme"}';
        $publicKey = hex2bin('5bae74215f807e1c320fdc48d74fe9c8b6cd77fa1c4ac3d1755b37a1fc7ad14e');
        $signature = hex2bin('0a5c370b1210091391b159891fd7cb8e289ac62d32ea520f88d42f9cb4ce94f754ec078fe6d1ad5066a5e549ff033063150d38c33138e66db9ecb63e42355307');
        self::assertIsString($publicKey);
        self::assertIsString($signature);
        $r = self::reservation();
        $receipt = self::receipt($r, 41);
        self::assertSame($message, ChargeReceiptJson::write($receipt, self::SOURCE));

        $authority = $this->authority(publicKey: $publicKey);
        $this->reserve($r);
        self::assertSame(BudgetDecision::Denied, $authority->record('acme', self::receipt($r, 41, 'receipt-43'), $signature));
        self::assertSame(BudgetDecision::Apply, $authority->record('acme', $receipt, $signature));
        self::assertSame(41, $authority->confirmed($r)?->actual);
    }

    #[Test]
    public function aLateReceiptSettlesAHeldCallOnceAndKeepsTheOverrun(): void
    {
        $r = self::reservation();
        $receipt = self::receipt($r, 41);
        $signature = $this->sign($receipt);
        self::assertSame(BudgetDecision::Denied, $this->authority->record('acme', $receipt, $signature));

        $this->reserve($r);
        $this->store->hold('acme', $r);
        self::assertEquals(BudgetEntry::hold($r), $this->store->settle('acme', $r, $this->authority));
        self::assertSame(BudgetDecision::Apply, $this->authority->record('acme', $receipt, $signature));

        // Another process, which knows only the public key, books it.
        $fresh = $this->authority();
        self::assertSame(BudgetDecision::Replay, $fresh->record('acme', $receipt, $signature));
        self::assertSame(BudgetDecision::Denied, $this->store->settle('globex', $r, $fresh));
        self::assertEquals($receipt->entry, $this->store->settle('acme', $r, $fresh));
        self::assertEquals($receipt->entry, $this->store->settle('acme', $r, $fresh));
        self::assertSame([41, 0, 1], $this->balance());
    }

    #[Test]
    public function aSignedChargeSettlesACallThatDiedBeforeItWasHeld(): void
    {
        $r = self::reservation();
        $receipt = self::receipt($r, 20);
        $this->reserve($r);
        self::assertSame(BudgetDecision::Apply, $this->authority->record('acme', $receipt, $this->sign($receipt)));

        self::assertEquals($receipt->entry, $this->store->settle('acme', $r, $this->authority));
        self::assertSame([20, 0, 0], $this->balance());
    }

    #[Test]
    #[Group('fail-closed')]
    public function aSignedReleaseWaitsUntilTheCallIsOver(): void
    {
        $r = self::reservation();
        $receipt = self::receipt($r, null);
        $this->reserve($r);
        self::assertSame(BudgetDecision::Apply, $this->authority->record('acme', $receipt, $this->sign($receipt)));

        self::assertSame(BudgetDecision::Denied, $this->store->settle('acme', $r, $this->authority));
        self::assertSame([0, 40, 0], $this->balance());
        $this->store->hold('acme', $r);
        self::assertEquals($receipt->entry, $this->store->settle('acme', $r, $this->authority));
        self::assertSame([0, 0, 0], $this->balance());
    }

    #[Test]
    #[Group('fail-closed')]
    public function aReceiptOfZeroIsNeitherAReleaseNorGoodForAnotherCall(): void
    {
        $r = self::reservation();
        $other = self::reservation('2');
        $foreign = self::reservation(tenant: 'globex');
        foreach ([$r, $other, $foreign] as $request) {
            self::assertSame(BudgetDecision::Apply, $this->reserve($request));
        }
        $zero = self::receipt($r, 0);
        $signature = $this->sign($zero);
        self::assertSame(BudgetDecision::Denied, $this->authority->record('globex', $zero, $signature));
        self::assertSame(BudgetDecision::Denied, $this->authority->record('acme', $zero, 'bad'));
        self::assertSame(BudgetDecision::Denied, $this->authority->record('acme', self::receipt($r, null), $signature));
        self::assertSame(BudgetDecision::Apply, $this->authority->record('acme', $zero, $signature));
        foreach ([$other, $foreign] as $request) {
            $tenant = $request->scope->tenant;
            $reuse = self::receipt($request, 0);
            self::assertSame(BudgetDecision::Denied, $this->authority->record($tenant, $reuse, $signature));
            self::assertSame(BudgetDecision::Conflict, $this->authority->record($tenant, $reuse, $this->sign($reuse)));
            self::assertNull($this->authority->confirmed($request));
        }
        $different = self::receipt($r, 10);
        self::assertSame(BudgetDecision::Conflict, $this->authority->record('acme', $different, $this->sign($different)));
        self::assertEquals(BudgetEntry::commit($r, 0), $this->authority->confirmed($r));
    }

    #[Test]
    #[Group('fail-closed')]
    public function anotherSourceOrAnotherKeyConfirmsNothing(): void
    {
        $r = self::reservation();
        $receipt = self::receipt($r, 20);
        $this->reserve($r);
        self::assertSame(BudgetDecision::Apply, $this->authority->record('acme', $receipt, $this->sign($receipt)));

        self::assertNull($this->authority(source: 'other')->confirmed($r));
        self::assertNull($this->authority(publicKey: sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()))->confirmed($r));
        self::assertEquals($receipt->entry, $this->authority->confirmed($r));
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('changesOfARow')]
    public function aChangedRowConfirmsNothing(string $change): void
    {
        $r = self::reservation();
        $receipt = self::receipt($r, 20);
        $this->reserve($r);
        $this->store->hold('acme', $r);
        self::assertSame(BudgetDecision::Apply, $this->authority->record('acme', $receipt, $this->sign($receipt)));

        // The table refuses some of these values. Whoever changes a row can change the table as well.
        $this->db->executeStatement('PRAGMA ignore_check_constraints = ON');
        $this->db->executeStatement('UPDATE kc_ai_charge_receipt SET ' . $change);

        self::assertNull($this->authority->confirmed($r));
        self::assertEquals(BudgetEntry::hold($r), $this->store->settle('acme', $r, $this->authority));
        self::assertSame([0, 40, 0], $this->balance());
    }

    /** @return iterable<string, array{string}> */
    public static function changesOfARow(): iterable
    {
        yield 'another amount' => ['amount_micros = 21'];
        yield 'an amount below zero' => ['amount_micros = -1'];
        yield 'a charge without an amount' => ['amount_micros = NULL'];
        yield 'no charge at all' => ["outcome = 'released', amount_micros = NULL"];
        yield 'nothing charged, with an amount' => ["outcome = 'released'"];
        yield 'an outcome that nobody knows' => ["outcome = 'waived'"];
        yield 'another reference' => ["receipt_id = 'receipt-43'"];
        yield 'a reference that no receipt has' => [sprintf("receipt_id = 'receipt 42', receipt_key = '%s'", hash('sha256', 'receipt 42'))];
        // This column keeps a reference from being used twice, and the signature does not cover it.
        yield 'another key for the same reference' => ["receipt_key = 'another'"];
        yield 'no signature' => ["signature_hex = 'not-hex'"];
    }

    #[Test]
    #[Group('fail-closed')]
    public function aReceiptThatTheDatabaseDidNotKeepIsAFailure(): void
    {
        $r = self::reservation();
        $receipt = self::receipt($r, 20);
        $this->reserve($r);
        $this->db->executeStatement('CREATE TRIGGER forget BEFORE INSERT ON kc_ai_charge_receipt BEGIN SELECT RAISE(IGNORE); END');

        $this->expectException(BudgetStorageException::class);
        $this->expectExceptionMessage('[AIP_5705] The database did not keep a write of the budget.');
        $this->authority->record('acme', $receipt, $this->sign($receipt));
    }

    #[Test]
    #[Group('fail-closed')]
    public function aDatabaseThatFailsIsNotAMissingReceipt(): void
    {
        $r = self::reservation();
        $receipt = self::receipt($r, 20);
        $signature = $this->sign($receipt);
        $this->reserve($r);
        $this->db->executeStatement('ALTER TABLE kc_ai_charge_receipt RENAME TO moved');

        foreach ([
            'The transaction of the budget could not be confirmed.' => fn(): mixed => $this->authority->record('acme', $receipt, $signature),
            'The budget could not be read.' => fn(): mixed => $this->authority->confirmed($r),
        ] as $rule => $step) {
            try {
                $step();
                self::fail('The missing table was not noticed.');
            } catch (BudgetStorageException $failure) {
                self::assertSame('[AIP_5705] ' . $rule, $failure->getMessage());
                self::assertInstanceOf(DatabaseException::class, $failure->getPrevious());
            }
        }
    }

    /** What the open transaction has written could still be undone, and what it reads can be old. */
    #[Test]
    #[Group('fail-closed')]
    #[TestWith(['the connection'])]
    #[TestWith(['a statement'])]
    #[TestWith(['the PDO handle'])]
    public function aReceiptIsNeitherStoredNorReadInsideATransaction(string $begunBy): void
    {
        $r = self::reservation();
        $receipt = self::receipt($r, 20);
        $signature = $this->sign($receipt);
        $this->reserve($r);
        self::begin($this->db, $begunBy);

        foreach ([
            'record' => fn(): mixed => $this->authority->record('acme', $receipt, $signature),
            'record for another tenant' => fn(): mixed => $this->authority->record('globex', $receipt, $signature),
            'confirmed' => fn(): mixed => $this->authority->confirmed($r),
        ] as $name => $step) {
            try {
                $step();
                self::fail("The step '{$name}' has worked inside a transaction of its caller.");
            } catch (OpenTransactionException $refused) {
                self::assertSame('[AIP_5708] The charge authority was called while its connection has an open transaction.', $refused->getMessage());
            }
        }
        $begunBy === 'the connection' ? $this->db->rollBack() : $this->db->executeStatement('ROLLBACK');
        self::assertNull($this->authority->confirmed($r));
    }

    /** With autocommit off, the look for the reservation has begun a transaction, and nobody would commit the receipt. */
    #[Test]
    #[Group('fail-closed')]
    public function aReceiptIsNotStoredInATransactionThatALookHasBegun(): void
    {
        $r = self::reservation();
        $receipt = self::receipt($r, 20);
        $this->reserve($r);
        $session = self::createStub(Connection::class);
        $session->method('nativeConnection')->willReturn($this->db->nativeConnection());
        $session->method('ping')->willReturn(true);
        $session->method('executeStatement')->willReturnCallback($this->db->executeStatement(...));
        $session->method('executeQuery')->willReturnCallback(function (string $sql, array $params): CachedResult {
            $rows = $this->db->executeQuery($sql, $params)->fetchAllAssociative();
            $this->db->executeStatement('BEGIN');

            return new CachedResult($rows);
        });

        try {
            $this->authority(connection: $session)->record('acme', $receipt, $this->sign($receipt));
            self::fail('A receipt was called stored although nobody commits it.');
        } catch (OpenTransactionException) {
            $this->db->executeStatement('ROLLBACK');
            self::assertNull($this->authority->confirmed($r));
        }
    }

    /** PDO calls a PostgreSQL session that was lost a transaction too. Nobody can end that one, so it is a failure of the database. */
    #[Test]
    #[Group('fail-closed')]
    public function aLostSessionIsAFailureAndNoOpenTransaction(): void
    {
        $this->db->executeStatement('BEGIN');
        $lost = self::createStub(Connection::class);
        $lost->method('nativeConnection')->willReturn($this->db->nativeConnection());
        $lost->method('ping')->willReturn(false);
        $lost->method('executeQuery')->willThrowException(ConnectionException::connectionLost());
        $receipt = self::receipt(self::reservation(), 20);

        $this->expectExceptionObject(BudgetStorageException::unreadable(ConnectionException::connectionLost()));
        $this->authority(connection: $lost)->record('acme', $receipt, $this->sign($receipt));
    }

    private static function begin(Connection $session, string $by): void
    {
        match ($by) {
            'the connection' => $session->beginTransaction(),
            'a statement' => $session->executeStatement('BEGIN'),
            default => self::handle($session)->beginTransaction(),
        };
    }

    private static function handle(Connection $session): \PDO
    {
        $handle = $session->nativeConnection();

        return $handle instanceof \PDO ? $handle : self::fail('The tests use PDO.');
    }

    /** It is part of the signed text, so it has one plain form. */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('malformedNames')]
    public function aSourceOfAnotherFormIsRefused(string $name): void
    {
        $this->expectException(InvalidChargeAuthorityException::class);
        $this->expectExceptionMessage('[AIP_5709] The name of the source is not 1 to 255 letters, digits or characters of ". _ : / -".');
        $this->authority(source: $name);
    }

    /** @return iterable<string, array{string}> */
    public static function malformedNames(): iterable
    {
        yield 'empty' => [''];
        yield 'a space before' => [' billing'];
        yield 'a line break after' => ["billing\n"];
        yield 'a letter outside of ASCII' => ['cobrança'];
        yield 'too long' => [str_repeat('b', 256)];
    }

    /** With such a key every signature would look forged, and every ceiling would stay held. */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('keysOfAnotherLength')]
    public function aPublicKeyOfAnotherLengthIsRefused(string $key): void
    {
        $this->expectException(InvalidChargeAuthorityException::class);
        $this->expectExceptionMessage('[AIP_5709] The public key is not the 32 raw bytes of an Ed25519 key.');
        $this->authority(publicKey: $key);
    }

    /** @return iterable<string, array{string}> */
    public static function keysOfAnotherLength(): iterable
    {
        yield 'no key' => [''];
        yield 'one byte too short' => [str_repeat("\x01", 31)];
        yield 'one byte too long' => [str_repeat("\x01", 33)];
        yield 'hexadecimal digits' => [str_repeat('5b', 32)];
    }

    #[Test]
    #[Group('fail-closed')]
    public function withoutSodiumNoAuthorityIsBuilt(): void
    {
        $code = <<<'PHP'
            require $argv[1];
            use KaririCode\AI\Platform\Integration\Database\DatabaseChargeAuthority;
            use KaririCode\Database\Core\Connection\ConnectionFactory;
            use KaririCode\Database\ValueObject\ConnectionParams;
            $db = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
            try {
                new DatabaseChargeAuthority(connection: $db, source: 'billing', publicKey: str_repeat('k', 32));
            } catch (Throwable $refused) {
                echo $refused->getMessage();
            }
            PHP;
        $process = proc_open(
            [PHP_BINARY, '-d', 'disable_functions=sodium_crypto_sign_verify_detached', '-r', $code, '--', \dirname(__DIR__, 2) . '/vendor/autoload.php'],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        self::assertIsResource($pipes[1]);
        $output = stream_get_contents($pipes[1]);

        self::assertSame(0, proc_close($process));
        self::assertSame('[AIP_5709] The PHP extension sodium is missing, so no signature can be checked.', $output);
    }

    #[Test]
    public function maximumChargeIsNotRounded(): void
    {
        $r = self::reservation();
        $receipt = self::receipt($r, PHP_INT_MAX);
        $this->reserve($r);
        self::assertSame(BudgetDecision::Apply, $this->authority->record('acme', $receipt, $this->sign($receipt)));
        self::assertEquals($receipt->entry, $this->store->settle('acme', $r, $this->authority));
        self::assertSame([PHP_INT_MAX], $this->db->executeQuery('SELECT actual_micros FROM kc_ai_reservation')->fetchNumeric());
    }

    private function authority(string $source = self::SOURCE, ?string $publicKey = null, ?Connection $connection = null): DatabaseChargeAuthority
    {
        return new DatabaseChargeAuthority(connection: $connection ?? $this->db, source: $source, publicKey: $publicKey ?? $this->publicKey);
    }

    /** @phpstan-impure */
    private function reserve(Reservation $reservation): BudgetDecision
    {
        $request = new ChatRequest('Is invoice 42 paid?', ChatCapability::StructuredResponse, new ObjectSchema([]));

        return $this->store->reserve($reservation->scope->tenant, $reservation, RequestDigest::of($request));
    }

    private static function reservation(string $number = '1', string $tenant = 'acme'): Reservation
    {
        return new Reservation(
            scope: new BudgetScope(tenant: $tenant, currency: 'USD', priceRevision: 'one'),
            key: new ReservationKey(id: 'reservation-of-' . $number, invocation: 'call-' . $number, attempt: 'attempt-1'),
            ceiling: 40,
        );
    }

    /** A charge, or the statement that nothing was charged. */
    private static function receipt(Reservation $r, ?int $amount, string $reference = 'receipt-42'): ChargeReceipt
    {
        return ChargeReceipt::forEntry(null === $amount ? BudgetEntry::release($r) : BudgetEntry::commit($r, $amount), $reference);
    }

    private function sign(ChargeReceipt $receipt): string
    {
        return sodium_crypto_sign_detached(ChargeReceiptJson::write($receipt, self::SOURCE), $this->secret);
    }

    /** @return array<int, mixed>|false */
    private function balance(): array|false
    {
        return $this->db->executeQuery("SELECT admission_spent, reserved_micros, blocked FROM kc_ai_budget WHERE tenant_id = 'acme'")->fetchNumeric();
    }
}
