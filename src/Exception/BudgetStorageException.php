<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Exception;

use KaririCode\Exception\RuntimeException;

/** The outcome may be uncertain. Discard the connection and reconcile. @internal */
final class BudgetStorageException extends RuntimeException
{
    private function __construct()
    {
        parent::__construct(errorCode: PlatformCode::BudgetStorage, message: 'The budget transaction could not be confirmed.');
    }

    public static function unconfirmed(): self
    {
        return new self();
    }
}
