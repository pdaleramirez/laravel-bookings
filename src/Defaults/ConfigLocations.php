<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Defaults;

use Pdaleramirez\LaravelBookings\Contracts\Locations;
use Pdaleramirez\LaravelBookings\Support\LocationCalendar;
use Pdaleramirez\LaravelBookings\Values\Location;

/** One location from `bookings.location`; its time zone defaults to the app's. */
final class ConfigLocations implements Locations
{
    public function current(): ?Location
    {
        $config = config('bookings.location');

        if (! is_array($config)) {
            return null;
        }

        return new Location(
            id: $config['id'] ?? 1,
            name: (string) ($config['name'] ?? ''),
            timezone: (string) ($config['timezone'] ?? LocationCalendar::fallbackZone()),
            address: $config['address'] ?? null,
            phone: $config['phone'] ?? null,
            email: $config['email'] ?? null,
            hours: array_values(array_filter((array) ($config['hours'] ?? []), 'is_array')),
        );
    }

    public function find(int|string $id): ?Location
    {
        $location = $this->current();

        return $location !== null && (string) $location->id === (string) $id ? $location : null;
    }
}
