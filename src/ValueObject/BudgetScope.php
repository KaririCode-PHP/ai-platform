<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\AI\Platform\Core\Name;
use KaririCode\AI\Platform\Exception\InvalidReservationException;

/**
 * Whose account pays for a call, in which currency and at which prices.
 *
 * - $tenant is the customer or the department that pays. Take it from your
 *   authenticated context, never from a request, a prompt or an answer.
 * - $currency has three capital letters, as in ISO 4217. The library does not
 *   know which ones exist.
 * - $priceRevision is your name for the list of prices that the ceiling was
 *   computed with. An account has one list at a time.
 *
 * Preconditions: the tenant and the price revision have 1 to 128 characters of
 * UTF-8 text without a control character.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Exception\InvalidReservationException;
 * use KaririCode\AI\Platform\ValueObject\BudgetScope;
 *
 * $scope = new BudgetScope(tenant: 'acme', currency: 'USD', priceRevision: '2026-12');
 * assert($scope->tenant === 'acme');
 *
 * try {
 *     new BudgetScope(tenant: 'acme', currency: 'usd', priceRevision: '2026-12');
 * } catch (InvalidReservationException $refused) {
 *     assert(str_contains($refused->getMessage(), 'three capital letters'));
 * }
 * assert(isset($refused));
 * ```
 *
 * References: KC-AI-010-R10; ADR-005.
 *
 * @experimental
 */
final readonly class BudgetScope
{
    /** @throws InvalidReservationException one of the names has another form, and the message says which one */
    public function __construct(
        public string $tenant,
        public string $currency,
        public string $priceRevision,
    ) {
        if (!Name::isValid($tenant)) {
            throw InvalidReservationException::tenant();
        }
        if (1 !== preg_match('/\A[A-Z]{3}\z/', $currency)) {
            throw InvalidReservationException::currency();
        }
        if (!Name::isValid($priceRevision)) {
            throw InvalidReservationException::priceRevision();
        }
    }
}
