<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Unit\Budget;

use KaririCode\AI\Platform\Budget\InvocationBudget;
use PHPUnit\Framework\TestCase;

final class InvocationBudgetTest extends TestCase
{
    public function testAdmitsWithinRemainingInvocationHeadroomAndRejectsExcess(): void
    {
        $budget = new InvocationBudget(limitMicros: 100, committedAndHeldMicros: 60);

        self::assertTrue($budget->admits(0));
        self::assertTrue($budget->admits(40));
        self::assertFalse($budget->admits(41));
    }

    public function testOverflowSafeNearPhpIntMax(): void
    {
        $budget = new InvocationBudget(limitMicros: PHP_INT_MAX, committedAndHeldMicros: PHP_INT_MAX - 10);

        self::assertTrue($budget->admits(10));
        self::assertFalse($budget->admits(11));
        self::assertFalse($budget->admits(PHP_INT_MAX));
    }

    public function testRejectsNegativeOrOverdrawnSnapshotsFailClosed(): void
    {
        self::assertFalse((new InvocationBudget(limitMicros: -1, committedAndHeldMicros: 0))->admits(0));
        self::assertFalse((new InvocationBudget(limitMicros: 100, committedAndHeldMicros: -1))->admits(0));
        self::assertFalse((new InvocationBudget(limitMicros: 100, committedAndHeldMicros: 0))->admits(-1));
        self::assertFalse((new InvocationBudget(limitMicros: 100, committedAndHeldMicros: 101))->admits(0));
    }
}
