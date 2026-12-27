<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Streaming;

use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\BudgetLedger;
use KaririCode\AI\Platform\Budget\BudgetScope;
use KaririCode\AI\Platform\Budget\BudgetState;
use KaririCode\AI\Platform\Budget\Reservation;
use KaririCode\AI\Platform\Budget\ReservationKey;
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
        }
    }

    public function testPartialOutputEvidenceRetainsObservedOverrunWithoutAccountingAuthority(): void
    {
        $usage = TerminalUsage::fromFinalReport(null, PHP_INT_MAX);
        self::assertTrue($usage->exceedsOutputCeiling(PHP_INT_MAX - 1));
        $unknown = TerminalUsage::unknown();
        self::assertNull($unknown->observedInputTokens);
        self::assertNull($unknown->observedOutputTokens);
        self::assertNull($unknown->exceedsOutputCeiling(0));
        $missing = TerminalUsage::fromFinalReport(null, null);
        self::assertNull($missing->observedInputTokens);
        self::assertNull($missing->observedOutputTokens);
        self::assertNull($missing->exceedsOutputCeiling(0));

        self::assertNull($usage->observedInputTokens);
        self::assertSame(PHP_INT_MAX, $usage->observedOutputTokens);
        self::assertNull($usage->inputTokens);
        self::assertNull($usage->outputTokens);
        self::assertFalse($usage->isAuthoritative());
        self::assertTrue($usage->exceedsOutputCeiling(PHP_INT_MAX - 1));
        self::assertFalse($usage->exceedsOutputCeiling(PHP_INT_MAX));
        self::assertNull($usage->exceedsOutputCeiling(null));
        self::assertTrue($usage->exceedsOutputCeiling(PHP_INT_MAX - 1));
        self::assertSame(PHP_INT_MAX, $usage->observedOutputTokens);
    }

    public function testAsymmetricMissingCountsAreNotInventedZeros(): void
    {
        $inputOnly = TerminalUsage::fromFinalReport(0, null);
        self::assertSame(0, $inputOnly->observedInputTokens);
        self::assertNull($inputOnly->observedOutputTokens);
        self::assertFalse($inputOnly->isAuthoritative());
        self::assertNull($inputOnly->exceedsOutputCeiling(0));

        $outputOnly = TerminalUsage::fromFinalReport(null, 0);
        self::assertNull($outputOnly->observedInputTokens);
        self::assertSame(0, $outputOnly->observedOutputTokens);
        self::assertFalse($outputOnly->isAuthoritative());
        self::assertFalse($outputOnly->exceedsOutputCeiling(0));

        foreach ([$inputOnly, $outputOnly] as $usage) {
            self::assertNull($usage->inputTokens);
            self::assertNull($usage->outputTokens);
        }
    }

    public function testAuthoritativeZeroAndOverrunsArePreserved(): void
    {
        $usage = TerminalUsage::fromFinalReport(0, 0);
        self::assertTrue($usage->isAuthoritative());
        self::assertSame(0, $usage->inputTokens);
        self::assertSame(0, $usage->outputTokens);
        self::assertSame(0, $usage->observedInputTokens);
        self::assertSame(0, $usage->observedOutputTokens);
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
        $reservation = Reservation::create($scope, new ReservationKey('reservation', 'invocation', 'attempt-1'), 100);
        self::assertNotNull($reservation);
        $ledger = new BudgetLedger($scope, 100, 0, 100, false);
        foreach ([TerminalUsage::unknown(), TerminalUsage::fromFinalReport(0, 0), TerminalUsage::fromFinalReport(0, null), TerminalUsage::fromFinalReport(null, PHP_INT_MAX)] as $usage) {
            // The adapter may have authoritative counts, but without verified
            // monetary evidence the existing accounting boundary retains the hold.
            self::assertSame($usage->inputTokens !== null, $usage->isAuthoritative());
            $held = BudgetEntry::hold($reservation);
            self::assertSame(BudgetDecision::Apply, $ledger->decide($held, BudgetEntry::reserve($reservation)));
            self::assertSame(BudgetDecision::Replay, $ledger->decide($held, $held));
            self::assertSame(BudgetState::HeldUnknown, $held->state);
            self::assertNull($held->actual);
            self::assertTrue($held->requiresReconciliation());
            $other = Reservation::create($scope, new ReservationKey('other', 'other-invocation', 'attempt-1'), 1);
            self::assertNotNull($other);
            self::assertSame(BudgetDecision::Denied, $ledger->decide(BudgetEntry::reserve($other), null));
        }
    }
}
