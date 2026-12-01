<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Contracts;

use Pdaleramirez\LaravelBookings\Values\Location;

/**
 * The `booking.*` and `integrations.turnstile_*` settings, optionally per location.
 */
interface Settings
{
    public function get(string $key, ?Location $location = null): mixed;
}
