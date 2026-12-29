<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Double;

use KaririCode\Database\Event\QueryExecuted;
use Psr\EventDispatcher\EventDispatcherInterface;

/** Keeps each statement that a connection has run, with the values that were bound and their types. */
final class StatementLog implements EventDispatcherInterface
{
    /** @var list<QueryExecuted> */
    private array $statements = [];

    /** @return list<QueryExecuted> what has run since the last time that somebody asked */
    public function take(): array
    {
        [$taken, $this->statements] = [$this->statements, []];

        return $taken;
    }

    #[\Override]
    public function dispatch(object $event): object
    {
        if ($event instanceof QueryExecuted) {
            $this->statements[] = $event;
        }

        return $event;
    }
}
