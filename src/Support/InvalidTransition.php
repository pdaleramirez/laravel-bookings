<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

use RuntimeException;

/** An action the booking's current status doesn't allow; `status` is the status read under the lock. */
final class InvalidTransition extends RuntimeException
{
    public function __construct(public readonly string $status)
    {
        parent::__construct("Not allowed while {$status}.");
    }
}
