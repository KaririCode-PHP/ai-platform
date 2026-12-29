<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Event;

use KaririCode\AI\Platform\Enum\BudgetDecision;
use KaririCode\AI\Platform\Enum\GovernedOperation;
use KaririCode\AI\Platform\Enum\SettlementStatus;
use KaririCode\AI\Platform\ValueObject\Reservation;

/**
 * One call of the GovernedInferenceExecutor, after its end: for which reservation, how it ended, what it cost and how
 * long it took.
 *
 * It has names and numbers and no text: not the question, not the answer and no message of an exception. The names of
 * the reservation are different for each question, so they belong into a log or a trace and not into the labels of a metric.
 *
 * - $tenantId is the tenant that the application passed. The reservation names one too, and a call for another one is denied.
 * - $status is null when an exception left the call. Then no model was called.
 * - $decision is there when the store refused.
 * - $actualMicros is the charge, once it is booked. Until then the ceiling of the reservation is the most that it can be.
 *
 * Preconditions: none. The library creates it.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none. A listener that throws an exception changes nothing.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Enum\GovernedOperation;
 * use KaririCode\AI\Platform\Enum\SettlementStatus;
 * use KaririCode\AI\Platform\Event\GovernedCallFinished;
 * use KaririCode\AI\Platform\ValueObject\BudgetScope;
 * use KaririCode\AI\Platform\ValueObject\Reservation;
 * use KaririCode\AI\Platform\ValueObject\ReservationKey;
 *
 * $lines = [];
 * $listener = static function (object $event) use (&$lines): void {   // the last argument of GovernedInferenceExecutor
 *     if ($event instanceof GovernedCallFinished) {
 *         $lines[] = sprintf('%s %s/%s: %s, %d ms', $event->operation->name, $event->tenantId,
 *             $event->reservation->key->id, $event->status->name ?? $event->failureClass, $event->nanoseconds / 1_000_000);
 *     }
 * };
 *
 * $listener(new GovernedCallFinished(
 *     operation: GovernedOperation::Execute,
 *     tenantId: 'acme',
 *     reservation: new Reservation(new BudgetScope('acme', 'USD', '2026-12'),
 *         new ReservationKey('question-7-attempt-1', 'question-7', 'attempt-1'), 5_000),
 *     status: SettlementStatus::Committed,
 *     decision: null,
 *     actualMicros: 1_200,
 *     nanoseconds: 840_000_000,
 *     failureClass: null,
 * ));
 * assert($lines === ['Execute acme/question-7-attempt-1: Committed, 840 ms']);
 * ```
 *
 * References: KC-AI-010-R14; ADR-006; Specification §4.
 *
 * @experimental
 */
final readonly class GovernedCallFinished
{
    /** @param class-string<\Throwable>|null $failureClass what the model, a gate, the store or the authority threw */
    public function __construct(
        public GovernedOperation $operation,
        public string $tenantId,
        public Reservation $reservation,
        public ?SettlementStatus $status,
        public ?BudgetDecision $decision,
        public ?int $actualMicros,
        public int $nanoseconds,
        public ?string $failureClass,
    ) {}
}
