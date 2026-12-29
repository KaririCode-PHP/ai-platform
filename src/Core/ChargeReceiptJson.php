<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Core;

use KaririCode\AI\Platform\ValueObject\ChargeReceipt;
use KaririCode\Serializer\Core\CanonicalJson;

/**
 * The text of a receipt: what the billing process signs, and what the application checks the signature against.
 *
 * It is canonical JSON, so a billing process in another language writes the same bytes. Amounts are decimal strings,
 * because many JSON readers round an integer above 2^53.
 *
 * Preconditions: `$source` is the name under which the application knows this billing process.
 *
 * Thread-safety: holds no state.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Core\ChargeReceiptJson;
 * use KaririCode\AI\Platform\ValueObject\BudgetEntry;
 * use KaririCode\AI\Platform\ValueObject\BudgetScope;
 * use KaririCode\AI\Platform\ValueObject\ChargeReceipt;
 * use KaririCode\AI\Platform\ValueObject\Reservation;
 * use KaririCode\AI\Platform\ValueObject\ReservationKey;
 *
 * // In the billing process: the provider's record "receipt-42" says that this call cost 1,200 micro-units.
 * $reservation = Reservation::create(
 *     scope: new BudgetScope(tenant: 'acme', currency: 'USD', priceRevision: '2026-12'),
 *     key: new ReservationKey(id: 'question-7-attempt-1', invocation: 'question-7', attempt: 'attempt-1'),
 *     ceiling: 5_000,
 * );
 * $receipt = ChargeReceipt::forEntry(BudgetEntry::commit($reservation, 1_200), reference: 'receipt-42');
 * $secretKey = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
 *
 * $signature = sodium_crypto_sign_detached(ChargeReceiptJson::write($receipt, source: 'billing'), $secretKey);
 *
 * assert(strlen($signature) === 64);
 * ```
 *
 * References: RFC 8785; RFC 8032; KC-AI-010-R09; ADR-006.
 *
 * @experimental
 */
final readonly class ChargeReceiptJson
{
    private const string PURPOSE = 'kariricode.ai.charge.v1';

    private function __construct() {}

    public static function write(ChargeReceipt $receipt, string $source): string
    {
        $entry = $receipt->entry;
        $r = $entry->reservation;

        return CanonicalJson::of([
            'purpose' => self::PURPOSE,
            'source' => $source,
            'receipt' => $receipt->reference,
            'tenant' => $r->scope->tenant,
            'reservation' => $r->key->id,
            'invocation' => $r->key->invocation,
            'attempt' => $r->key->attempt,
            'currency' => $r->scope->currency,
            'price_revision' => $r->scope->priceRevision,
            'ceiling_micros' => (string) $r->ceiling,
            'outcome' => $entry->state->value,
            'actual_micros' => null === $entry->actual ? null : (string) $entry->actual,
        ]);
    }
}
