<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\ValueObject;

use KaririCode\Serializer\Core\CanonicalJson;

/** Unsigned assertion. Only a trusted billing authority can attest this exact binding. @internal */
final readonly class ChargeReceipt
{
    private function __construct(public BudgetEntry $entry, public string $reference) {}

    public static function forEntry(BudgetEntry $entry, string $reference): ?self
    {
        if (!$entry->isFinal() || 1 !== preg_match('/\A[A-Za-z0-9._:\/-]{1,255}\z/', $reference)) {
            return null;
        }

        return new self($entry, $reference);
    }

    /** Decimal strings preserve the full integer domain across canonical JSON implementations. */
    public function message(string $source): string
    {
        $r = $this->entry->reservation;

        return CanonicalJson::of([
            'purpose' => 'kariricode.ai.charge.v1',
            'source' => $source,
            'receipt' => $this->reference,
            'tenant' => $r->scope->tenant,
            'reservation' => $r->key->id,
            'invocation' => $r->key->invocation,
            'attempt' => $r->key->attempt,
            'currency' => $r->scope->currency,
            'price_revision' => $r->scope->priceRevision,
            'ceiling_micros' => (string) $r->ceiling,
            'outcome' => $this->entry->state->value,
            'actual_micros' => null === $this->entry->actual ? null : (string) $this->entry->actual,
        ]);
    }
}
