<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Integration;

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\BudgetScope;
use KaririCode\AI\Platform\Budget\BudgetState;
use KaririCode\AI\Platform\Budget\ChargeReceipt;
use KaririCode\AI\Platform\Budget\Reservation;
use KaririCode\AI\Platform\Budget\ReservationKey;
use KaririCode\AI\Platform\Chat\ChatResult;
use KaririCode\AI\Platform\Contract\ChargeAuthority;
use KaririCode\AI\Platform\Governance\DispatchOutcome;
use KaririCode\AI\Platform\Governance\GovernedInferenceExecutor;
use KaririCode\AI\Platform\Governance\SettlementStatus;
use KaririCode\AI\Platform\Integration\Database\DatabaseBudgetStore;
use KaririCode\AI\Platform\Integration\Database\DatabaseChargeAuthority;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\ValueObject\ConnectionParams;
use PHPUnit\Framework\Attributes\Test;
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
        $this->db->executeStatement("INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros) VALUES ('a','USD','one',100),('b','USD','one',100)");
        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);
        $this->publicKey = sodium_crypto_sign_publickey($pair);
        $this->authority = new DatabaseChargeAuthority(writer: $this->db, source: self::SOURCE, publicKey: $this->publicKey);
        $this->store = new DatabaseBudgetStore($this->db);
    }

    private function reservation(string $number = '1', string $tenant = 'a'): Reservation
    {
        $r = Reservation::create(
            scope: new BudgetScope(tenant: $tenant, currency: 'USD', priceRevision: 'one'),
            key: new ReservationKey(id: 'r' . $number, invocation: '1' === $number ? 'i' : 'i' . $number, attempt: '1'),
            ceiling: 40,
        );
        self::assertNotNull($r);

        return $r;
    }

    private function receipt(Reservation $r, ?int $amount, string $reference = 'receipt-42'): ChargeReceipt
    {
        $entry = null === $amount ? BudgetEntry::release($r) : BudgetEntry::commit($r, $amount);
        self::assertNotNull($entry);
        $receipt = ChargeReceipt::forEntry($entry, $reference);
        self::assertNotNull($receipt);

        return $receipt;
    }

    private function sign(ChargeReceipt $receipt): string
    {
        return sodium_crypto_sign_detached($receipt->message(self::SOURCE), $this->secret);
    }

    #[Test]
    public function independentOpenSslReceiptVector(): void
    {
        // Sorted, compact ASCII JSON generated independently of PHP Serializer.
        // OpenSSL signed the exact bytes without a trailing newline.
        $message = '{"actual_micros":"41","attempt":"1","ceiling_micros":"40","currency":"USD","invocation":"i","outcome":"committed","price_revision":"one","purpose":"kariricode.ai.charge.v1","receipt":"receipt-42","reservation":"r1","source":"billing/account-1","tenant":"a"}';
        $pk = hex2bin('599cd0c104cbdcf053943956164d7df148e5b2ddaf8239850cd23394ff0e03e1');
        $signature = hex2bin('4b9c4061fd4801f919ccf29a7d02330f951a2d11dcf98b5672f22845aed513719d0cfd351eed8602cae2515433d671806ce675f932bbc64fb84a7ef16d676a0d');
        self::assertIsString($pk);
        self::assertIsString($signature);
        $r = $this->reservation();
        $receipt = $this->receipt($r, 41);
        self::assertSame($message, $receipt->message(self::SOURCE));
        $authority = new DatabaseChargeAuthority(writer: $this->db, source: self::SOURCE, publicKey: $pk);
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($r)));
        self::assertSame(BudgetDecision::Apply, $authority->record('a', $receipt, $signature));
        self::assertSame(41, $authority->confirmed($r)?->actual);
        $altered = $this->receipt($r, 41, 'receipt-43');
        self::assertSame(BudgetDecision::Denied, $authority->record('a', $altered, $signature));
    }

    #[Test]
    public function lateReceiptResolvesHoldOnlyOnceAndPreservesOverrun(): void
    {
        $r = $this->reservation();
        $receipt = $this->receipt($r, 41);
        $signature = $this->sign($receipt);
        self::assertSame(BudgetDecision::Denied, $this->authority->record('a', $receipt, $signature));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::reserve($r)));
        self::assertSame(BudgetDecision::Apply, $this->authority->record('a', $receipt, $signature));
        self::assertSame(BudgetDecision::Denied, $this->store->reconcile('a', $r, $this->authority));
        self::assertSame(BudgetDecision::Apply, $this->store->apply('a', BudgetEntry::hold($r)));
        $fresh = new DatabaseChargeAuthority(writer: $this->db, source: self::SOURCE, publicKey: $this->publicKey);
        self::assertSame(BudgetDecision::Replay, $fresh->record('a', $receipt, $signature));
        self::assertSame(BudgetDecision::Denied, $this->store->reconcile('b', $r, $fresh));
        self::assertSame(BudgetDecision::Apply, $this->store->reconcile('a', $r, $fresh));
        self::assertSame(BudgetDecision::Replay, $this->store->reconcile('a', $r, $fresh));
        self::assertSame([41, 0, 1], $this->db->executeQuery("SELECT admission_spent, reserved_micros, blocked FROM kc_ai_budget WHERE tenant_id = 'a'")->fetchNumeric());
    }

    #[Test]
    public function signedZeroCannotAuthorizeReleaseOrCrossAttemptReuse(): void
    {
        $r = $this->reservation();
        $other = $this->reservation('2');
        $foreign = $this->reservation(tenant: 'b');
        foreach ([$r, $other, $foreign] as $request) {
            self::assertSame(BudgetDecision::Apply, $this->store->apply($request->scope->tenant, BudgetEntry::reserve($request)));
        }
        $zero = $this->receipt($r, 0);
        $signature = $this->sign($zero);
        self::assertSame(BudgetDecision::Denied, $this->authority->record('b', $zero, $signature));
        self::assertSame(BudgetDecision::Denied, $this->authority->record('a', $zero, 'bad'));
        self::assertSame(BudgetDecision::Denied, $this->authority->record('a', $this->receipt($r, null), $signature));
        self::assertSame(BudgetDecision::Apply, $this->authority->record('a', $zero, $signature));
        foreach ([$other, $foreign] as $request) {
            $tenant = $request->scope->tenant;
            $reuse = $this->receipt($request, 0);
            self::assertSame(BudgetDecision::Denied, $this->authority->record($tenant, $reuse, $signature));
            self::assertSame(BudgetDecision::Conflict, $this->authority->record($tenant, $reuse, $this->sign($reuse)));
            self::assertNull($this->authority->confirmed($request));
        }
        $different = $this->receipt($r, 10);
        self::assertSame(BudgetDecision::Conflict, $this->authority->record('a', $different, $this->sign($different)));
        $confirmed = $this->authority->confirmed($r);
        self::assertNotNull($confirmed);
        self::assertSame(BudgetState::Committed, $confirmed->state);
        self::assertSame(0, $confirmed->actual);
    }

    #[Test]
    public function tamperingOrWrongAuthorityKeepsHold(): void
    {
        $r = $this->reservation();
        $receipt = $this->receipt($r, 20);
        $this->store->apply('a', BudgetEntry::reserve($r));
        $this->store->apply('a', BudgetEntry::hold($r));
        self::assertSame(BudgetDecision::Denied, $this->store->reconcile('a', $r, $this->authority));
        self::assertSame(BudgetDecision::Apply, $this->authority->record('a', $receipt, $this->sign($receipt)));
        $other = new DatabaseChargeAuthority(writer: $this->db, source: 'other', publicKey: $this->publicKey);
        self::assertNull($other->confirmed($r));
        $wrong = new DatabaseChargeAuthority(writer: $this->db, source: self::SOURCE, publicKey: sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
        self::assertNull($wrong->confirmed($r));
        $this->db->executeStatement('UPDATE kc_ai_charge_receipt SET amount_micros = 21');
        self::assertNull($this->authority->confirmed($r));
        $this->db->executeStatement("UPDATE kc_ai_charge_receipt SET amount_micros = 20, signature_hex = 'not-hex'");
        self::assertSame(BudgetDecision::Denied, $this->store->reconcile('a', $r, $this->authority));
        self::assertSame(['held_unknown', null], $this->db->executeQuery('SELECT state, actual_micros FROM kc_ai_reservation')->fetchNumeric());
    }

    #[Test]
    public function independentReceiptPermitsExplicitRelease(): void
    {
        $r = $this->reservation();
        $receipt = $this->receipt($r, null);
        $executor = new GovernedInferenceExecutor($this->store, $this->authority);
        $result = $executor->execute('a', $r, function () use ($receipt): DispatchOutcome {
            $this->authority->record('a', $receipt, $this->sign($receipt));

            return DispatchOutcome::noChargeConfirmed();
        });
        self::assertSame(SettlementStatus::Released, $result->status);
        self::assertNull($result->actualMicros);
        self::assertNull(ChargeReceipt::forEntry(BudgetEntry::hold($r), 'receipt'));
        self::assertNull(ChargeReceipt::forEntry(BudgetEntry::release($r), ''));
    }

    #[Test]
    public function recoveryRejectsForeignOrNonFinalEntries(): void
    {
        $r = $this->reservation();
        $this->store->apply('a', BudgetEntry::reserve($r));
        $this->store->apply('a', BudgetEntry::hold($r));
        $authority = self::createStub(ChargeAuthority::class);
        $authority->method('confirmed')->willReturn(BudgetEntry::release($this->reservation('2')), BudgetEntry::reserve($r));
        self::assertSame(BudgetDecision::Denied, $this->store->reconcile('a', $r, $authority));
        self::assertSame(BudgetDecision::Denied, $this->store->reconcile('a', $r, $authority));
        self::assertSame(['held_unknown'], $this->db->executeQuery('SELECT state FROM kc_ai_reservation')->fetchNumeric());
    }

    #[Test]
    public function maximumChargeIsNotRounded(): void
    {
        $r = $this->reservation();
        $receipt = $this->receipt($r, PHP_INT_MAX);
        $this->store->apply('a', BudgetEntry::reserve($r));
        $this->store->apply('a', BudgetEntry::hold($r));
        self::assertSame(BudgetDecision::Apply, $this->authority->record('a', $receipt, $this->sign($receipt)));
        self::assertSame(BudgetDecision::Apply, $this->store->reconcile('a', $r, $this->authority));
        self::assertSame([PHP_INT_MAX], $this->db->executeQuery('SELECT actual_micros FROM kc_ai_reservation')->fetchNumeric());
    }

    #[Test]
    public function providerClaimAloneCannotSettle(): void
    {
        $r = $this->reservation();
        $executor = new GovernedInferenceExecutor($this->store, $this->authority);
        $result = $executor->execute('a', $r, static fn(): DispatchOutcome => DispatchOutcome::knownCharge(ChatResult::refused(), 10));
        self::assertSame(SettlementStatus::HeldUnknown, $result->status);
        self::assertNull($result->result);
    }
}
