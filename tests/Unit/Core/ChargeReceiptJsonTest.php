<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Core;

use KaririCode\AI\Platform\Core\ChargeReceiptJson;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\BudgetScope;
use KaririCode\AI\Platform\ValueObject\ChargeReceipt;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\ReservationKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Python wrote the expected texts: json.dumps() with sorted keys, no spaces and no escapes for letters. */
final class ChargeReceiptJsonTest extends TestCase
{
    #[Test]
    public function aChargeHasItsAmountAsText(): void
    {
        self::assertSame(
            '{"actual_micros":"41","attempt":"attempt-1","ceiling_micros":"40","currency":"USD","invocation":"call-1","outcome":"committed","price_revision":"one","purpose":"kariricode.ai.charge.v1","receipt":"receipt-42","reservation":"reservation-of-1","source":"billing/account-1","tenant":"acme"}',
            self::text(BudgetEntry::commit(self::reservation(), 41)),
        );
    }

    #[Test]
    public function aReleaseHasNoAmount(): void
    {
        self::assertSame(
            '{"actual_micros":null,"attempt":"attempt-1","ceiling_micros":"40","currency":"USD","invocation":"call-1","outcome":"released","price_revision":"one","purpose":"kariricode.ai.charge.v1","receipt":"receipt-42","reservation":"reservation-of-1","source":"billing/account-1","tenant":"acme"}',
            self::text(BudgetEntry::release(self::reservation())),
        );
    }

    #[Test]
    public function theLargestAmountIsNotRoundedAndLettersAreNotEscaped(): void
    {
        $r = self::reservation(new ReservationKey(id: 'reservation-of-1', invocation: 'fatura "42" / março', attempt: '1ª'), PHP_INT_MAX);

        self::assertSame(
            '{"actual_micros":"9223372036854775807","attempt":"1ª","ceiling_micros":"9223372036854775807","currency":"USD","invocation":"fatura \"42\" / março","outcome":"committed","price_revision":"one","purpose":"kariricode.ai.charge.v1","receipt":"receipt-42","reservation":"reservation-of-1","source":"billing:eu/account-1","tenant":"acme"}',
            self::text(BudgetEntry::commit($r, PHP_INT_MAX), 'billing:eu/account-1'),
        );
    }

    private static function text(?BudgetEntry $entry, string $source = 'billing/account-1'): string
    {
        self::assertNotNull($entry);
        $receipt = ChargeReceipt::forEntry($entry, 'receipt-42');
        self::assertNotNull($receipt);

        return ChargeReceiptJson::write($receipt, $source);
    }

    private static function reservation(?ReservationKey $key = null, int $ceiling = 40): Reservation
    {
        $r = Reservation::create(
            scope: new BudgetScope(tenant: 'acme', currency: 'USD', priceRevision: 'one'),
            key: $key ?? new ReservationKey(id: 'reservation-of-1', invocation: 'call-1', attempt: 'attempt-1'),
            ceiling: $ceiling,
        );
        self::assertNotNull($r);

        return $r;
    }
}
