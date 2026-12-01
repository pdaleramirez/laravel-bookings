<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Contracts;

use Pdaleramirez\LaravelBookings\Values\Location;

/** The name the owner goes by in its Google Calendar's title (`google.calendar_name`'s `:name`). */
interface CalendarNames
{
    public function for(?Location $location): string;
}
