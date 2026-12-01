<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Tests\Fixtures;

use Pdaleramirez\LaravelBookings\Models\BookingRequest;

/** A host's subclass of the request model, configured in `bookings.models.booking_request`. */
final class HostBookingRequest extends BookingRequest
{
    public static int $created = 0;

    protected static function booted(): void
    {
        static::created(fn () => self::$created++);
    }
}
