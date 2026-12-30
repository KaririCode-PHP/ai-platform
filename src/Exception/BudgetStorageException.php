<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\RuntimeException;

/**
 * The database did not do what the budget asked of it. A later call may succeed.
 *
 * What the database said is the previous exception. It is for the operator: it can name a tenant, a reservation or an
 * SQL statement, so it does not belong into an answer to a client.
 *
 * Preconditions: none.
 *
 * Thread-safety: belongs to the request that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Exception\BudgetStorageException;
 * use KaririCode\AI\Platform\Exception\PlatformCode;
 *
 * $lost = new \PDOException('SQLSTATE[HY000]: server closed the connection');
 * $failure = BudgetStorageException::unconfirmed($lost);
 *
 * assert($failure->errorCode === PlatformCode::BudgetStorage && $failure->getPrevious() === $lost);
 * assert($failure->getMessage() === '[AIP_5705] The transaction of the budget could not be confirmed.');
 * ```
 *
 * References: KC-AI-010-R06, R09; ADR-006; SECURITY.md.
 *
 * @experimental
 */
final class BudgetStorageException extends RuntimeException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: PlatformCode::BudgetStorage, message: $message, previous: $previous);
    }

    /**
     * The change may be stored and may be missing: the connection can break after the database has committed. Make the
     * same call again. It finds what is there.
     */
    public static function unconfirmed(?\Throwable $previous = null): self
    {
        return new self('The transaction of the budget could not be confirmed.', $previous);
    }

    /** Nothing was changed. */
    public static function unreadable(\Throwable $previous): self
    {
        return new self('The budget could not be read.', $previous);
    }

    /** The database reported success and changed no row, for example because of a trigger. The transaction was undone. */
    public static function writeNotKept(): self
    {
        return new self('The database did not keep a write of the budget.');
    }
}
