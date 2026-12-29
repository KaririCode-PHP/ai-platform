<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Double;

use KaririCode\AI\Platform\Contract\BudgetStore;
use KaririCode\AI\Platform\Contract\ChargeAuthority;
use KaririCode\AI\Platform\Enum\BudgetDecision;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\RequestDigest;
use KaririCode\AI\Platform\ValueObject\Reservation;

/** Keeps to the contract of a store and notes its calls. A test can choose an answer, or the step that fails. */
final class RecordingBudgetStore implements BudgetStore
{
    /** @var list<string> */
    public array $calls = [];
    /** @var list<RequestDigest> */
    public array $requests = [];

    public function __construct(
        private readonly BudgetDecision $reserved = BudgetDecision::Apply,
        private readonly BudgetDecision $held = BudgetDecision::Apply,
        private readonly BudgetEntry|BudgetDecision|null $settled = null,
        private readonly string $failsAt = '',
        private readonly \Throwable $failure = new \RuntimeException('The database is gone.'),
    ) {}

    #[\Override]
    public function reserve(string $authenticatedTenant, Reservation $reservation, RequestDigest $request): BudgetDecision
    {
        $this->requests[] = $request;
        $this->note('reserve', $authenticatedTenant);

        return $this->reserved;
    }

    #[\Override]
    public function hold(string $authenticatedTenant, Reservation $reservation): BudgetDecision
    {
        $this->note('hold', $authenticatedTenant);

        return $this->held;
    }

    #[\Override]
    public function settle(string $authenticatedTenant, Reservation $reservation, ChargeAuthority $authority): BudgetEntry|BudgetDecision
    {
        $this->note('settle', $authenticatedTenant);

        return $this->settled ?? $authority->confirmed($reservation) ?? BudgetEntry::hold($reservation);
    }

    private function note(string $step, string $tenant): void
    {
        $this->calls[] = $step . ' ' . $tenant;
        if ($step === $this->failsAt) {
            throw $this->failure;
        }
    }
}
