<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Contract;

use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\Reservation;

/**
 * Trusted host lookup independent of the dispatch callable.
 *
 * Return a final entry derived from authenticated provider evidence bound to
 * this exact reservation. Never reuse a receipt across attempts. Return null
 * for usage reports, calculated estimates or missing billing confirmation.
 *
 * @api
 */
interface ChargeAuthority
{
    public function confirmed(Reservation $reservation): ?BudgetEntry;
}
