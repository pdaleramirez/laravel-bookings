<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;

/**
 * Finds a request of the current owner by its ULID, with what the resources need; another owner's
 * ULID is a 404 like an unknown one.
 */
final class BookingLookup
{
    public const RELATIONS = ['booking', 'customer', 'latestEvent', 'events.user'];

    public static function find(mixed $ulid): BookingRequest
    {
        return Bookings::model('booking_request')::query()
            ->with(self::RELATIONS)
            ->where('ulid', strtolower((string) $ulid))
            ->firstOrFail();
    }
}
