<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

use Pdaleramirez\LaravelBookings\Models\Booking;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;

/**
 * The four statuses staff see, derived from the request and the booking it became.
 */
final class BookingStatus
{
    public const PENDING = 'pending';

    public const CONFIRMED = 'confirmed';

    public const DECLINED = 'declined';

    public const CANCELLED = 'cancelled';

    public const ALL = [self::PENDING, self::CONFIRMED, self::DECLINED, self::CANCELLED];

    public static function of(BookingRequest $request): string
    {
        return match ($request->status) {
            BookingRequest::DECLINED => self::DECLINED,
            BookingRequest::ACCEPTED => $request->booking?->status === Booking::CANCELLED ? self::CANCELLED : self::CONFIRMED,
            default => self::PENDING,
        };
    }
}
