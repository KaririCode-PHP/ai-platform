<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Streaming;

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\BudgetLedger;
use KaririCode\AI\Platform\Budget\BudgetScope;
use KaririCode\AI\Platform\Budget\BudgetState;
use KaririCode\AI\Platform\Budget\Reservation;
use KaririCode\AI\Platform\Exception\InvalidProviderResponseException;
use KaririCode\AI\Platform\Exception\InvalidResponsePolicyException;
use KaririCode\AI\Platform\Streaming\TerminalUsage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TerminalUsageTest extends TestCase
{
    public function testUnknownReportCannotBeInterpretedAsZeroUsage(): void
    {
        foreach ([TerminalUsage::unknown(), TerminalUsage::fromFinalReport(null, null), TerminalUsage::fromFinalReport(0, null), TerminalUsage::fromFinalReport(null, 42)] as $usage) {
            self::assertFalse($usage->isAuthoritative());
            self::assertNull($usage->inputTokens);
            self::assertNull($usage->outputTokens);
            self::assertNull($usage->exceedsOutputCeiling(0));
        }
    }

    public function testAuthoritativeZeroAndOverrunsArePreserved(): void
    {
        $usage = TerminalUsage::fromFinalReport(0, 0);
        self::assertTrue($usage->isAuthoritative());
        self::assertSame(0, $usage->inputTokens);
        self::assertSame(0, $usage->outputTokens);
        self::assertFalse($usage->exceedsOutputCeiling(0));
        self::assertNull($usage->exceedsOutputCeiling(null));

        $usage = TerminalUsage::fromFinalReport(PHP_INT_MAX, PHP_INT_MAX);
        self::assertSame(PHP_INT_MAX, $usage->inputTokens);
        self::assertSame(PHP_INT_MAX, $usage->outputTokens);
        self::assertTrue($usage->exceedsOutputCeiling(PHP_INT_MAX - 1));
        self::assertFalse($usage->exceedsOutputCeiling(PHP_INT_MAX));
    }

    #[DataProvider('malformedCounts')]
    public function testMalformedCountsAreNotCoerced(mixed $input, mixed $output): void
    {
        $this->expectException(InvalidProviderResponseException::class);
        TerminalUsage::fromFinalReport($input, $output);
    }

    /** @return iterable<string, array{mixed, mixed}> */
    public static function malformedCounts(): iterable
    {
        yield 'negative input' => [-1, 0];
        yield 'negative output' => [0, -1];
        yield 'string' => ['0', 0];
        yield 'boolean' => [false, 0];
        yield 'float' => [0, 0.0];
        yield 'float overflow' => [PHP_INT_MAX + 1.0, 0];
        yield 'fraction' => [0, 1.5];
        yield 'array' => [[], null];
        yield 'object' => [null, new \stdClass()];
        yield 'missing plus malformed' => [null, -1];
    }

    public function testNegativeHostCeilingIsNotAcceptedEvenWithUnknownUsage(): void
    {
        $this->expectException(InvalidResponsePolicyException::class);
        TerminalUsage::unknown()->exceedsOutputCeiling(-1);
    }

    public function testUnknownUsageAndEvenReportedZeroDoNotAuthorizeRelease(): void
    {
        $scope = new BudgetScope('tenant', 'USD', 'price');
        $reservation = Reservation::create($scope, 'reservation', 'invocation', 100);
        self::assertNotNull($reservation);
        $ledger = new BudgetLedger($scope, 100, 0, 100, false);
        foreach ([TerminalUsage::unknown(), TerminalUsage::fromFinalReport(0, 0)] as $usage) {
            // The adapter may have authoritative counts, but without verified
            // monetary evidence the existing accounting boundary retains the hold.
            self::assertSame($usage->inputTokens !== null, $usage->isAuthoritative());
            $held = BudgetEntry::hold($reservation);
            self::assertSame(BudgetDecision::Apply, $ledger->decide($held, BudgetEntry::reserve($reservation)));
            self::assertSame(BudgetState::HeldUnknown, $held->state);
            self::assertNull($held->actual);
            self::assertTrue($held->requiresReconciliation());
            $other = Reservation::create($scope, 'other', 'other-invocation', 1);
            self::assertNotNull($other);
            self::assertSame(BudgetDecision::Denied, $ledger->decide(BudgetEntry::reserve($other), null));
        }
    }
}
