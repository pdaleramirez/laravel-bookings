<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

use LogicException;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Contracts\Settings;

/**
 * Booking references `{prefix}-{YYMM}-{NNNN}`: the month in the location's zone, numbered per owner and
 * month from 0001. Deleted requests keep their numbers.
 */
final class BookingReferences
{
    /** The longest prefix. */
    public const MAX_PREFIX = 10;

    /** The largest number in a month: eight digits. */
    public const MAX_NUMBER = 99999999;

    /** The reference column's length: the longest prefix, "-YYMM-" and the largest number. */
    public const COLUMN_LENGTH = 24;

    /** The next reference. Call inside the storing transaction: the locking read holds the month's range. */
    public static function next(LocationCalendar $calendar): string
    {
        $stem = self::stem($calendar);

        $last = Bookings::model('booking_request')::withTrashed()
            ->where('reference', 'like', $stem.'%')
            // Longer first, so 10000 sorts after 9999. References are ASCII, so bytes are characters.
            ->orderByRaw('LENGTH(reference) DESC, reference DESC')
            ->lockForUpdate()
            ->value('reference');

        $number = $last === null ? 1 : (int) substr((string) $last, strlen($stem)) + 1;

        if ($number > self::MAX_NUMBER) {
            throw new LogicException('No booking reference numbers are left this month.');
        }

        return $stem.sprintf('%04d', $number);
    }

    /** A reference that looks real, for a honeypot hit: nothing is stored, so nothing is reserved. */
    public static function decoy(?LocationCalendar $calendar): string
    {
        return self::stem($calendar).sprintf('%04d', random_int(1, 9999));
    }

    private static function stem(?LocationCalendar $calendar): string
    {
        $month = $calendar?->today() ?? now(LocationCalendar::fallbackZone());
        $prefix = (string) app(Settings::class)->get('booking.reference_prefix', $calendar?->location);

        if (strlen($prefix) > self::MAX_PREFIX) {
            throw new LogicException('The booking reference prefix may have at most '.self::MAX_PREFIX.' characters.');
        }

        return $prefix.'-'.$month->format('ym').'-';
    }
}
