<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Tests\Fixtures;

use Pdaleramirez\LaravelBookings\Contracts\OwnerContext;

/** A host with several owners (tenants); tests switch the current one. */
final class FixedOwner implements OwnerContext
{
    public function __construct(public int|string|null $current = null) {}

    public function id(): int|string|null
    {
        return $this->current;
    }

    public function logContext(): array
    {
        return $this->current === null ? [] : ['tenant' => $this->current];
    }
}
