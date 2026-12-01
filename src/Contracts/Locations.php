<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Contracts;

use Pdaleramirez\LaravelBookings\Values\Location;

/**
 * Where bookings take place.
 */
interface Locations
{
    /** The location new requests go to, or null when none takes requests. */
    public function current(): ?Location;

    /** A location by its key, including one no longer active (its bookings still show it). */
    public function find(int|string $id): ?Location;
}
