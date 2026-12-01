<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Defaults;

use Pdaleramirez\LaravelBookings\Contracts\Settings;
use Pdaleramirez\LaravelBookings\Values\Location;

/** Settings from `bookings.defaults`, the same for every location. */
final class ConfigSettings implements Settings
{
    public function get(string $key, ?Location $location = null): mixed
    {
        return ((array) config('bookings.defaults', []))[$key] ?? null;
    }
}
