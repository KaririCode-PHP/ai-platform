<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Double;

use KaririCode\ServiceClient\Contract\Transport;
use KaririCode\ServiceClient\Enum\Protocol;
use KaririCode\ServiceClient\ValueObject\ServiceRequest;
use KaririCode\ServiceClient\ValueObject\ServiceResponse;

/** Gives one response or fails, and keeps the requests that it got. Nothing leaves the process. */
final class ScriptedTransport implements Transport
{
    /** @var list<ServiceRequest> */
    public array $requests = [];

    public function __construct(private readonly ServiceResponse|\Throwable $answer) {}

    #[\Override]
    public function send(ServiceRequest $request): ServiceResponse
    {
        $this->requests[] = $request;

        return $this->answer instanceof ServiceResponse ? $this->answer : throw $this->answer;
    }

    #[\Override]
    public function supports(Protocol $protocol): bool
    {
        return Protocol::Http === $protocol;
    }
}
