<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Support;

/** What a log, an error page or a tool that collects exceptions can get out of an object. */
final readonly class Shown
{
    private function __construct() {}

    /** PHP keeps the arguments of a call in an exception when zend.exception_ignore_args is off, as it is by default. */
    public static function withArguments(\Closure $act): mixed
    {
        $before = ini_set('zend.exception_ignore_args', '0');

        try {
            return $act();
        } finally {
            ini_set('zend.exception_ignore_args', (string) $before);
        }
    }

    /** The words of an exception and of its previous ones, their data, and the arguments of every call to a library. */
    public static function failure(\Throwable $failure): string
    {
        $shown = '';

        for ($current = $failure; null !== $current; $current = $current->getPrevious()) {
            $shown .= $current->getMessage() . "\n" . print_r(get_object_vars($current), true);
            foreach ($current->getTrace() as $frame) {
                $class = $frame['class'] ?? '';
                if (str_starts_with($class, 'KaririCode\\') && !str_contains($class, '\Tests\\')) {
                    // The frames of an exception inside of an argument belong to the test. This loop reads that exception itself.
                    $arguments = array_map(static fn(mixed $value): mixed => $value instanceof \Throwable ? $value::class : $value, $frame['args'] ?? []);
                    $shown .= $class . '::' . $frame['function'] . print_r($arguments, true);
                }
            }
        }

        return $shown;
    }

    public static function dump(object $object): string
    {
        ob_start();
        var_dump($object);

        return ob_get_clean() . print_r($object, true) . var_export($object, true) . json_encode($object, JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
