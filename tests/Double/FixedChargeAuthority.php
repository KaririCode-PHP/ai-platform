<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Double;

use KaririCode\AI\Platform\Contract\ChargeAuthority;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\Reservation;

/** Says the same about every reservation, or fails when it is asked. */
final readonly class FixedChargeAuthority implements ChargeAuthority
{
    public function __construct(private ?BudgetEntry $evidence, private ?\Throwable $failure = null) {}

    #[\Override]
    public function confirmed(Reservation $reservation): ?BudgetEntry
    {
        return null === $this->failure ? $this->evidence : throw $this->failure;
    }
}
