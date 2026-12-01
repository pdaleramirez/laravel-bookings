<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Defaults;

use Pdaleramirez\LaravelBookings\Contracts\CalendarNames;
use Pdaleramirez\LaravelBookings\Values\Location;

/** The location's name, else the app's. */
final class LocationCalendarNames implements CalendarNames
{
    public function for(?Location $location): string
    {
        return (string) ($location?->name ?: config('app.name'));
    }
}
