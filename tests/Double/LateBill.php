<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Double;

use KaririCode\AI\Platform\Contract\ChargeAuthority;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\Reservation;

/** Does not know what a call cost until the test writes it here. */
final class LateBill implements ChargeAuthority
{
    public ?int $micros = null;

    #[\Override]
    public function confirmed(Reservation $reservation): ?BudgetEntry
    {
        return null === $this->micros ? null : BudgetEntry::commit($reservation, $this->micros);
    }
}
