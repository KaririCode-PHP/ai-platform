<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * The connection of the budget is inside a transaction of the application, or its session does not commit each statement
 * by itself (autocommit is off).
 *
 * A rollback of that transaction would also undo the reservation of a call that was made. End the transaction first and
 * leave autocommit on, or give the budget a connection of its own.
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
 * use KaririCode\AI\Platform\Exception\OpenTransactionException;
 * use KaririCode\AI\Platform\Exception\PlatformCode;
 *
 * assert(OpenTransactionException::aroundABudgetStep()->errorCode === PlatformCode::OpenTransaction);
 * ```
 *
 * References: KC-AI-010-R06, R09; ADR-006.
 *
 * @experimental
 */
final class OpenTransactionException extends ConfigurationException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: PlatformCode::OpenTransaction, message: $message);
    }

    public static function aroundABudgetStep(): self
    {
        return new self('The budget store was called while its connection has an open transaction.');
    }

    /** What that transaction reads can be old, and what it writes can still be undone. */
    public static function aroundAReceipt(): self
    {
        return new self('The charge authority was called while its connection has an open transaction.');
    }
}
