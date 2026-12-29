<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Budget;

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\BudgetLedger;
use KaririCode\AI\Platform\Budget\BudgetScope;
use KaririCode\AI\Platform\Budget\Reservation;
use KaririCode\AI\Platform\Budget\ReservationKey;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class BudgetLedgerTest extends TestCase
{
    #[Test]
    public function onlyExactNonnegativeMicrosAreAccepted(): void
    {
        $reservation = self::reservation(ceiling: 0);
        foreach ([false, true, null, 1.0, 0.001, '0', -1] as $bad) {
            self::assertNull(Reservation::create(scope: new BudgetScope(tenant: 'a', currency: 'USD', priceRevision: 'v1'), key: new ReservationKey(id: 'r', invocation: 'i', attempt: '1'), ceiling: $bad));
            self::assertNull(BudgetEntry::commit($reservation, $bad));
        }
        $zero = BudgetEntry::commit($reservation, 0);
        self::assertNotNull($zero);
        self::assertSame(0, $zero->actual);
        self::assertFalse($zero->requiresReconciliation());
    }

    #[Test]
    public function identityBounds(): void
    {
        foreach (['usd', 'US', 'EURO', "USD\n"] as $currency) {
            self::assertNull(Reservation::create(scope: new BudgetScope(tenant: 'a', currency: $currency, priceRevision: 'v1'), key: new ReservationKey(id: 'r', invocation: 'i', attempt: '1'), ceiling: 0));
        }
        foreach (['', "a\0b", "\xFF", str_repeat('a', 129)] as $bad) {
            self::assertNull(Reservation::create(scope: new BudgetScope(tenant: 'a', currency: 'USD', priceRevision: 'v1'), key: new ReservationKey(id: $bad, invocation: 'i', attempt: '1'), ceiling: 1));
            self::assertNull(Reservation::create(scope: new BudgetScope(tenant: $bad, currency: 'USD', priceRevision: 'v1'), key: new ReservationKey(id: 'r', invocation: 'i', attempt: '1'), ceiling: 1));
            self::assertNull(Reservation::create(scope: new BudgetScope(tenant: 'a', currency: 'USD', priceRevision: $bad), key: new ReservationKey(id: 'r', invocation: 'i', attempt: '1'), ceiling: 1));
            self::assertNull(Reservation::create(scope: new BudgetScope(tenant: 'a', currency: 'USD', priceRevision: 'v1'), key: new ReservationKey(id: 'r', invocation: $bad, attempt: '1'), ceiling: 1));
            self::assertNull(Reservation::create(scope: new BudgetScope(tenant: 'a', currency: 'USD', priceRevision: 'v1'), key: new ReservationKey(id: 'r', invocation: 'i', attempt: $bad), ceiling: 1));
        }
        self::assertSame(128, mb_strlen(self::reservation(id: str_repeat('é', 128))->key->id, 'UTF-8'));
    }

    #[Test]
    public function admissionUsesRemainingHeadroomWithoutOverflow(): void
    {
        $ledger = self::ledger(limit: PHP_INT_MAX, spent: PHP_INT_MAX - 60, reserved: 20);
        $next = BudgetEntry::reserve(self::reservation());
        self::assertSame(BudgetDecision::Apply, $ledger->decide($next, null));
        self::assertSame(BudgetDecision::Denied, $ledger->decide(BudgetEntry::reserve(self::reservation(ceiling: 41)), null));
        foreach ([self::ledger(spent: -1), self::ledger(reserved: -1), self::ledger(spent: 101),
            self::ledger(spent: 70, reserved: 31), self::ledger(blocked: true)] as $invalid) {
            self::assertSame(BudgetDecision::Denied, $invalid->decide($next, null));
        }
    }

    #[Test]
    public function zeroCeilingAtExactHeadroomAndInvalidSnapshots(): void
    {
        $zero = BudgetEntry::reserve(self::reservation(ceiling: 0));
        self::assertSame(BudgetDecision::Apply, self::ledger(limit: 0)->decide($zero, null));
        self::assertSame(BudgetDecision::Apply, self::ledger(spent: 100)->decide($zero, null));
        self::assertSame(BudgetDecision::Apply, self::ledger(spent: 60, reserved: 40)->decide($zero, null));
        self::assertSame(BudgetDecision::Denied, self::ledger(spent: 101)->decide($zero, null));
        self::assertSame(BudgetDecision::Denied, self::ledger(spent: 60, reserved: 41)->decide($zero, null));
        self::assertSame(BudgetDecision::Denied, self::ledger(limit: PHP_INT_MAX, spent: PHP_INT_MAX, reserved: 1)->decide($zero, null));
    }

    #[Test]
    public function reservationBindingIsStrictAndTenantScoped(): void
    {
        $ledger = self::ledger();
        $current = BudgetEntry::reserve(self::reservation());
        foreach ([self::reservation(tenant: 'b'), self::reservation(currency: 'EUR')] as $foreign) {
            self::assertFalse($current->reservation->matches($foreign));
            self::assertSame(BudgetDecision::Denied, $ledger->decide(BudgetEntry::hold($foreign), $current));
        }
        foreach ([self::reservation(id: '01'), self::reservation(invocation: 'other'), self::reservation(attempt: '2'),
            self::reservation(price: 'v2'), self::reservation(ceiling: 39)] as $changed) {
            self::assertSame(BudgetDecision::Conflict, $ledger->decide(BudgetEntry::reserve($changed), $current));
        }
        self::assertSame(BudgetDecision::Denied, $ledger->decide(BudgetEntry::reserve(self::reservation(price: 'v2')), null));
    }

    #[Test]
    public function transitionsRemainIdempotentAcrossPriceChangesAndBlocks(): void
    {
        $ledger = self::ledger(blocked: true);
        $old = self::reservation(price: 'old');
        $reserve = BudgetEntry::reserve($old);
        $hold = BudgetEntry::hold($old);
        $release = BudgetEntry::release($old);
        $commit = BudgetEntry::commit($old, 40);
        $overrun = BudgetEntry::commit($old, PHP_INT_MAX);
        self::assertNotNull($commit);
        self::assertNotNull($overrun);
        self::assertTrue($hold->requiresReconciliation());
        self::assertNull($hold->actual);
        self::assertFalse($reserve->requiresReconciliation());
        self::assertFalse($release->requiresReconciliation());
        self::assertFalse($commit->requiresReconciliation());
        self::assertTrue($overrun->requiresReconciliation());
        self::assertSame(PHP_INT_MAX, $overrun->actual);
        foreach ([$reserve, $hold, $release, $commit] as $current) {
            self::assertSame(BudgetDecision::Replay, $ledger->decide($reserve, $current));
            self::assertSame(BudgetDecision::Replay, $ledger->decide($current, $current));
        }
        foreach ([$hold, $release, $commit] as $next) {
            self::assertSame(BudgetDecision::Denied, $ledger->decide($next, null));
        }
        self::assertSame(BudgetDecision::Apply, $ledger->decide($hold, $reserve));
        self::assertSame(BudgetDecision::Apply, $ledger->decide($release, $hold));
        self::assertSame(BudgetDecision::Apply, $ledger->decide($overrun, $hold));
        self::assertSame(BudgetDecision::Conflict, $ledger->decide($overrun, $commit));
        self::assertSame(BudgetDecision::Conflict, $ledger->decide($commit, $release));
        self::assertSame(BudgetDecision::Conflict, $ledger->decide($hold, $commit));
    }

    #[Test]
    #[Group('fail-closed')]
    public function whileACallMayRunOnlyAChargeSettlesIt(): void
    {
        $r = self::reservation();
        $charge = BudgetEntry::commit($r, 0);
        self::assertNotNull($charge);

        self::assertSame(BudgetDecision::Denied, self::ledger()->decide(BudgetEntry::release($r), BudgetEntry::reserve($r)));
        self::assertSame(BudgetDecision::Apply, self::ledger()->decide($charge, BudgetEntry::reserve($r)));
    }

    private static function reservation(
        string $tenant = 'a',
        string $id = '1',
        string $invocation = 'i',
        string $attempt = '1',
        string $currency = 'USD',
        string $price = 'v1',
        int $ceiling = 40,
    ): Reservation {
        $request = Reservation::create(
            scope: new BudgetScope(tenant: $tenant, currency: $currency, priceRevision: $price),
            key: new ReservationKey(id: $id, invocation: $invocation, attempt: $attempt),
            ceiling: $ceiling,
        );
        self::assertNotNull($request);

        return $request;
    }

    private static function ledger(int $limit = 100, int $spent = 0, int $reserved = 0, bool $blocked = false): BudgetLedger
    {
        return new BudgetLedger(scope: new BudgetScope(tenant: 'a', currency: 'USD', priceRevision: 'v1'), limit: $limit, spent: $spent, reserved: $reserved, blocked: $blocked);
    }
}
