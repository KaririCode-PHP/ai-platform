<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Core;

/**
 * One rule for every name that is stored and compared: tenants, invocations,
 * attempts and price revisions (KC-AI-010, Names).
 *
 * One database cuts a text at a NUL, and with a line break in it one name would
 * look like two in a log.
 *
 * @internal
 */
final readonly class Name
{
    private function __construct() {}

    public static function isValid(string $name): bool
    {
        return 1 === preg_match('/\A[^\p{Cc}]{1,128}\z/u', $name);
    }
}
