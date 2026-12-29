<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Governance;

use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\Reservation;
use KaririCode\AI\Platform\Chat\ChatResult;

/**
 * An answer that is ready and that nobody may use yet, because nobody has
 * confirmed what it cost.
 *
 * It names the open reservation and shows nothing of the answer: it has no
 * property with it, var_dump() shows only that a value is hidden, and
 * serialize() fails. An application that already works with an answer has no
 * reason left to settle its cost, and the held ceilings would add up until the
 * account refuses everything (ADR-006). GovernedInferenceExecutor::settle()
 * gives the answer out as soon as the cost is confirmed.
 *
 * The answer lives in the memory of this process. When the process ends, the
 * answer is gone, and the reservation stays open until evidence arrives.
 *
 * Preconditions: none. The executor creates it.
 *
 * Thread-safety: immutable, so safe to share inside one process.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Budget\BudgetScope;
 * use KaririCode\AI\Platform\Budget\Reservation;
 * use KaririCode\AI\Platform\Budget\ReservationKey;
 * use KaririCode\AI\Platform\Chat\ChatResult;
 * use KaririCode\AI\Platform\Governance\WithheldAnswer;
 *
 * $reservation = Reservation::create(new BudgetScope('acme', 'USD', '2026-12'),
 *     new ReservationKey('question-7-attempt-1', 'question-7', 'attempt-1'), 5_000);
 * assert($reservation !== null);
 * $withheld = new WithheldAnswer($reservation, ChatResult::refused());   // the executor does this
 *
 * assert($withheld->reservation->key->invocation === 'question-7');
 * assert(!str_contains(print_r($withheld, true), 'Refused'));            // not even that it refused
 * ```
 *
 * References: KC-AI-010-R09; ADR-006.
 *
 * @experimental
 */
final readonly class WithheldAnswer
{
    private \SensitiveParameterValue $answer;

    /** @internal Only the executor withholds an answer. */
    public function __construct(public Reservation $reservation, #[\SensitiveParameter] ChatResult $answer)
    {
        $this->answer = new \SensitiveParameterValue($answer);
    }

    /** @internal The answer, for the confirmed cost of its own reservation only. */
    public function confirmedBy(BudgetEntry $cost): ?ChatResult
    {
        return $cost->isFinal() && $this->reservation->matches($cost->reservation) ? self::typed($this->answer->getValue()) : null;
    }

    private static function typed(mixed $answer): ?ChatResult
    {
        return $answer instanceof ChatResult ? $answer : null;
    }
}
