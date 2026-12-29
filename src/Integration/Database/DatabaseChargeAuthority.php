<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Integration\Database;

use KaririCode\AI\Platform\Contract\ChargeAuthority;
use KaririCode\AI\Platform\Core\ChargeReceiptJson;
use KaririCode\AI\Platform\Enum\BudgetDecision;
use KaririCode\AI\Platform\Enum\BudgetState;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\AI\Platform\Exception\OpenTransactionException;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\ChargeReceipt;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Enum\ParameterType;
use KaririCode\Database\Exception\QueryException;

/** Verify host billing attestations, independently of provider dispatch. @internal */
final readonly class DatabaseChargeAuthority implements ChargeAuthority
{
    /** Source and raw Ed25519 public key come from trusted host configuration. */
    public function __construct(private Connection $writer, private string $source, private string $publicKey) {}

    private function authentic(ChargeReceipt $receipt, string $signature): bool
    {
        return 1 === preg_match('/\A[A-Za-z0-9._:\/-]{1,255}\z/', $this->source)
            && \function_exists('sodium_crypto_sign_verify_detached')
            && \strlen($this->publicKey) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            && \strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
            && sodium_crypto_sign_verify_detached(signature: $signature, message: ChargeReceiptJson::write($receipt, $this->source), public_key: $this->publicKey);
    }

    /** Persist independently so a crash before settlement leaves recoverable evidence. */
    public function record(string $authenticatedTenant, ChargeReceipt $receipt, string $signature): BudgetDecision
    {
        $this->requireNoTransaction();
        $reservation = $receipt->entry->reservation;
        if ($authenticatedTenant !== $reservation->scope->tenant || !$this->authentic($receipt, $signature)) {
            return BudgetDecision::Denied;
        }

        $row = StoredBudget::row($this->writer, $reservation);
        if (null === $row || !StoredBudget::entry($row)->reservation->matches($reservation)) {
            return BudgetDecision::Denied;
        }

        try {
            return $this->insert($receipt, $signature);
        } catch (BudgetStorageException $failure) {
            throw $failure;
        } catch (\Throwable $error) {
            return self::isTaken($error) ? $this->compare($receipt) : throw BudgetStorageException::unconfirmed($error);
        }
    }

    private function insert(ChargeReceipt $receipt, string $signature): BudgetDecision
    {
        $entry = $receipt->entry;
        $count = $this->writer->executeStatement(
            sql: 'INSERT INTO kc_ai_charge_receipt (tenant_id, reservation_id, source_key, receipt_id, receipt_key, outcome, amount_micros, signature_hex) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            params: [$entry->reservation->scope->tenant, $entry->reservation->key->id, hash('sha256', $this->source), $receipt->reference, hash('sha256', $receipt->reference), $entry->state->value, $entry->actual, bin2hex($signature)],
            types: [6 => null === $entry->actual ? ParameterType::NULL->value : ParameterType::INTEGER->value],
        );

        return 1 === $count ? BudgetDecision::Apply : throw BudgetStorageException::writeNotKept();
    }

    /** The reservation has a receipt already, or the reference of this one was used before. */
    private static function isTaken(\Throwable $error): bool
    {
        return $error instanceof QueryException && $error->getCode() === QueryException::uniqueViolation()->getCode();
    }

    private function compare(ChargeReceipt $receipt): BudgetDecision
    {
        $stored = $this->read($receipt->entry->reservation);

        return null !== $stored && ChargeReceiptJson::write($stored, $this->source) === ChargeReceiptJson::write($receipt, $this->source)
            ? BudgetDecision::Replay : BudgetDecision::Conflict;
    }

    #[\Override]
    public function confirmed(Reservation $reservation): ?BudgetEntry
    {
        $this->requireNoTransaction();

        return $this->read($reservation)?->entry;
    }

    private function requireNoTransaction(): void
    {
        if ($this->writer->isTransactionActive()) {
            throw OpenTransactionException::aroundAReceipt();
        }
    }

    private function read(Reservation $reservation): ?ChargeReceipt
    {
        try {
            $row = $this->writer->executeQuery(
                'SELECT receipt_id, receipt_key, outcome, amount_micros, signature_hex FROM kc_ai_charge_receipt WHERE tenant_id = ? AND reservation_id = ? AND source_key = ?',
                [$reservation->scope->tenant, $reservation->key->id, hash('sha256', $this->source)],
            )->fetchAssociative();
        } catch (\Throwable $error) {
            throw BudgetStorageException::unreadable($error);
        }
        if (false === $row || !\is_string($row['receipt_id']) || hash('sha256', $row['receipt_id']) !== $row['receipt_key']) {
            return null;
        }

        return $this->verifyRow(reservation: $reservation, reference: $row['receipt_id'], row: $row);
    }

    /** @param array<string,mixed> $row */
    private function verifyRow(Reservation $reservation, string $reference, array $row): ?ChargeReceipt
    {
        $signature = self::decodeSignature($row['signature_hex'] ?? null);
        if (null === $signature || !\array_key_exists('amount_micros', $row)) {
            return null;
        }

        $entry = match ($row['outcome'] ?? null) {
            BudgetState::Committed->value => BudgetEntry::commit($reservation, $row['amount_micros']),
            BudgetState::Released->value => null === $row['amount_micros'] ? BudgetEntry::release($reservation) : null,
            default => null,
        };
        $receipt = null === $entry ? null : ChargeReceipt::forEntry($entry, $reference);

        return null !== $receipt && $this->authentic($receipt, $signature) ? $receipt : null;
    }

    private static function decodeSignature(mixed $hex): ?string
    {
        if (!\is_string($hex) || 1 !== preg_match('/\A[a-f0-9]{128}\z/', $hex)) {
            return null;
        }

        $bytes = hex2bin($hex);

        return false === $bytes ? null : $bytes;
    }
}
