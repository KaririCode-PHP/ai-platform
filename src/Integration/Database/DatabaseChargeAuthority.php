<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Integration\Database;

use KaririCode\AI\Platform\Contract\ChargeAuthority;
use KaririCode\AI\Platform\Core\ChargeReceiptJson;
use KaririCode\AI\Platform\Enum\BudgetDecision;
use KaririCode\AI\Platform\Enum\BudgetState;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\AI\Platform\Exception\CorruptRecordException;
use KaririCode\AI\Platform\Exception\InvalidChargeAuthorityException;
use KaririCode\AI\Platform\Exception\InvalidChargeException;
use KaririCode\AI\Platform\Exception\OpenTransactionException;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\ChargeReceipt;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Enum\ParameterType;
use KaririCode\Database\Exception\QueryException;

/**
 * A charge authority for an application whose billing process can tell what
 * one call cost. The process signs a receipt for each call, and this class
 * keeps it and confirms it.
 *
 * The signature is checked when a receipt arrives, and again each time it is
 * read. A row that somebody changed confirms nothing.
 *
 * Preconditions: the tables of resources/database/budget.sql and of
 * charge-receipts.sql exist, and the connection writes to the primary server
 * and has no open transaction, and autocommit is on. The name of the source
 * and the public key come from your configuration. The private key stays in the
 * billing process.
 *
 * Thread-safety: safe between processes. One connection serves one process.
 *
 * Side effects: record() writes one row. confirmed() only reads.
 *
 * Example:
 *
 * ```php
 * use Composer\InstalledVersions;
 * use KaririCode\AI\Platform\Core\ChargeReceiptJson;
 * use KaririCode\AI\Platform\Enum\BudgetDecision;
 * use KaririCode\AI\Platform\Enum\ChatCapability;
 * use KaririCode\AI\Platform\Integration\Database\DatabaseBudgetStore;
 * use KaririCode\AI\Platform\Integration\Database\DatabaseChargeAuthority;
 * use KaririCode\AI\Platform\ValueObject\BudgetEntry;
 * use KaririCode\AI\Platform\ValueObject\BudgetScope;
 * use KaririCode\AI\Platform\ValueObject\ChargeReceipt;
 * use KaririCode\AI\Platform\ValueObject\ChatRequest;
 * use KaririCode\AI\Platform\ValueObject\ObjectSchema;
 * use KaririCode\AI\Platform\ValueObject\RequestDigest;
 * use KaririCode\AI\Platform\ValueObject\Reservation;
 * use KaririCode\AI\Platform\ValueObject\ReservationKey;
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $db = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
 * $tables = InstalledVersions::getInstallPath('kariricode/ai-platform') . '/resources/database/';
 * $db->executeStatement((string) file_get_contents($tables . 'budget.sql'));
 * $db->executeStatement((string) file_get_contents($tables . 'charge-receipts.sql'));
 * $db->executeStatement("INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros)
 *     VALUES ('acme', 'USD', '2026-12', 1000000)");
 *
 * $store = new DatabaseBudgetStore($db, static fn() => new DateTimeImmutable());
 * $reservation = new Reservation(new BudgetScope('acme', 'USD', '2026-12'),
 *     new ReservationKey('question-7-attempt-1', 'question-7', 'attempt-1'), 5_000);
 * $store->reserve('acme', $reservation, RequestDigest::of(new ChatRequest('Is invoice 42 paid?',
 *     ChatCapability::StructuredResponse, new ObjectSchema([]))));
 *
 * // the billing process: it alone has the private key
 * $keys = sodium_crypto_sign_keypair();
 * $charge = BudgetEntry::commit($reservation, 1_200);
 * $receipt = ChargeReceipt::forEntry($charge, 'bill-2026-12-0042');
 * $signature = sodium_crypto_sign_detached(ChargeReceiptJson::write($receipt, 'billing'),
 *     sodium_crypto_sign_secretkey($keys));
 *
 * // your application: it knows the public key
 * $authority = new DatabaseChargeAuthority(connection: $db, source: 'billing',
 *     publicKey: sodium_crypto_sign_publickey($keys));
 * $first = $authority->record('acme', $receipt, $signature);
 * $again = $authority->record('acme', $receipt, $signature);
 * assert($first === BudgetDecision::Apply && $again === BudgetDecision::Replay);
 *
 * $booked = $store->settle('acme', $reservation, $authority);
 * assert($booked instanceof BudgetEntry && $booked->actual === 1_200);
 * ```
 *
 * References: KC-AI-010-R09; ADR-006.
 *
 * @experimental
 */
final readonly class DatabaseChargeAuthority implements ChargeAuthority
{
    /** @var non-empty-string */
    private string $publicKey;

    /**
     * @param string $source the name of the billing process, which every receipt names too
     * @param string $publicKey the 32 raw bytes, neither hexadecimal digits nor base64
     *
     * @throws InvalidChargeAuthorityException no receipt could ever be confirmed with this set-up
     */
    public function __construct(private Connection $connection, private string $source, string $publicKey)
    {
        if (1 !== preg_match('/\A[A-Za-z0-9._:\/-]{1,255}\z/', $source)) {
            throw InvalidChargeAuthorityException::unnamedSource();
        }
        if (!\function_exists('sodium_crypto_sign_verify_detached')) {
            throw InvalidChargeAuthorityException::withoutSodium();
        }
        if ('' === $publicKey || \strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw InvalidChargeAuthorityException::keyOfAnotherLength();
        }
        $this->publicKey = $publicKey;
    }

    /**
     * Keeps a receipt of the billing process, once.
     *
     * It is stored on its own, so it is still there when this process ends before the reservation is settled. Replay
     * means that the same receipt is there already. Conflict means that the reservation has another receipt, or that
     * the reference was used for another reservation: a person has to look at it. Denied means that the tenant, the
     * reservation or the signature is not right.
     *
     * @throws BudgetStorageException the database cannot say whether the receipt is stored; send it again
     * @throws CorruptRecordException a stored row cannot be right, and a person has to look at it
     * @throws OpenTransactionException the connection has an open transaction, and nothing is stored
     */
    public function record(string $authenticatedTenant, ChargeReceipt $receipt, string $signature): BudgetDecision
    {
        $this->requireNoTransaction();
        $reservation = $receipt->entry->reservation;
        if ($authenticatedTenant !== $reservation->scope->tenant || !$this->authentic($receipt, $signature)) {
            return BudgetDecision::Denied;
        }

        $row = StoredBudget::row($this->connection, $reservation);
        if (null === $row || !StoredBudget::entry($row)->reservation->matches($reservation)) {
            return BudgetDecision::Denied;
        }

        // Asked again, because with autocommit off the statement before this one has begun a transaction.
        $this->requireNoTransaction();

        try {
            return $this->insert($receipt, $signature);
        } catch (BudgetStorageException $failure) {
            throw $failure;
        } catch (\Throwable $error) {
            return self::isTaken($error) ? $this->compare($receipt) : throw BudgetStorageException::unconfirmed($error);
        }
    }

    /**
     * @throws BudgetStorageException the receipts cannot be read
     * @throws OpenTransactionException the connection has an open transaction
     */
    #[\Override]
    public function confirmed(Reservation $reservation): ?BudgetEntry
    {
        $this->requireNoTransaction();

        return $this->read($reservation)?->entry;
    }

    private function requireNoTransaction(): void
    {
        if (StoredBudget::isInTransaction($this->connection)) {
            throw OpenTransactionException::aroundAReceipt();
        }
    }

    private function authentic(ChargeReceipt $receipt, string $signature): bool
    {
        return \strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
            && sodium_crypto_sign_verify_detached(signature: $signature, message: ChargeReceiptJson::write($receipt, $this->source), public_key: $this->publicKey);
    }

    private function insert(ChargeReceipt $receipt, string $signature): BudgetDecision
    {
        $entry = $receipt->entry;
        $count = $this->connection->executeStatement(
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

    private function read(Reservation $reservation): ?ChargeReceipt
    {
        try {
            $row = $this->connection->executeQuery(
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

    /**
     * The receipt in a row, or null when the row proves nothing.
     *
     * @param array<string,mixed> $row
     */
    private function verifyRow(Reservation $reservation, string $reference, array $row): ?ChargeReceipt
    {
        $signature = self::decodeSignature($row['signature_hex'] ?? null);

        try {
            $entry = self::statedBy($row, $reservation);
            $receipt = null === $entry ? null : ChargeReceipt::forEntry($entry, $reference);
        } catch (InvalidChargeException) {
            // No receipt has such an amount or such a reference: somebody has changed the row.
            return null;
        }

        return null !== $receipt && null !== $signature && $this->authentic($receipt, $signature) ? $receipt : null;
    }

    /** @param array<string,mixed> $row */
    private static function statedBy(array $row, Reservation $reservation): ?BudgetEntry
    {
        return match ($row['outcome'] ?? null) {
            BudgetState::Committed->value => BudgetEntry::commit($reservation, $row['amount_micros'] ?? null),
            BudgetState::Released->value => isset($row['amount_micros']) ? null : BudgetEntry::release($reservation),
            default => null,
        };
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
