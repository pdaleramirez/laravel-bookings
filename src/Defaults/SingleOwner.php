<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Defaults;

use Pdaleramirez\LaravelBookings\Contracts\OwnerContext;

/** A single-site app: no owner. */
final class SingleOwner implements OwnerContext
{
    public function id(): int|string|null
    {
        return null;
    }

    public function logContext(): array
    {
        return [];
    }
}
