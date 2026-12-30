<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Support;

/** A process of its own that dies in the middle of its work, as in a crash of the machine. */
final readonly class Child
{
    private const int SECONDS = 30;

    private function __construct() {}

    /** @param \Closure(): mixed $work what the process does until it calls die() */
    public static function runUntilItDies(\Closure $work): void
    {
        $pid = pcntl_fork();
        if (-1 === $pid) {
            throw new \RuntimeException('The test could not start a process.');
        }
        if (0 === $pid) {
            pcntl_alarm(self::SECONDS);

            try {
                $work();
            } catch (\Throwable $failure) {
                fwrite(STDERR, $failure . "\n");
            }
            // Not exit(): the parent, which is PHPUnit, has destructors and shutdown functions in here.
            posix_kill(posix_getpid(), SIGTERM);
        }

        pcntl_waitpid($pid, $status);
        if (!\is_int($status) || !pcntl_wifsignaled($status) || SIGKILL !== pcntl_wtermsig($status)) {
            throw new \RuntimeException('The process has not died where the test wanted it.');
        }
    }

    /** No destructor, no finally block and no shutdown function runs after this. */
    public static function die(): never
    {
        posix_kill(posix_getpid(), SIGKILL);
        exit(1);
    }
}
