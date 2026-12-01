<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support\Mail;

use Carbon\CarbonImmutable;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Support\LocationCalendar;
use Pdaleramirez\LaravelBookings\Values\Sender;

/** The placeholder values a request's emails use. */
final class RequestValues
{
    /** @return array<string, string> */
    public static function for(BookingRequest $request, LocationCalendar $calendar, Sender $sender): array
    {
        $location = $calendar->location;

        return [
            'customer_name' => (string) $request->name,
            'service' => self::service((string) $request->service_name),
            'reference' => (string) $request->reference,
            'preferred_schedule' => self::date($request).', '.self::time($request),
            'location_name' => $location->name,
            'location_address' => (string) $location->address,
            'location_phone' => (string) $location->phone,
            'sender_name' => (string) $sender->name,
        ];
    }

    /** "Consultation — help me choose" → "Consultation": the hint after a dash is dropped. */
    public static function service(string $name): string
    {
        return trim(preg_split('/\s+[—–-]\s+/u', $name, 2)[0] ?? $name);
    }

    /** "December 8, 2026", or "Next available date". */
    public static function date(BookingRequest $request): string
    {
        return $request->preferred_date === null
            ? (string) __('bookings::mail.next_available')
            : CarbonImmutable::parse($request->preferred_date->toDateString())->format('F j, Y');
    }

    /** "Tuesday, December 8, 2026 at 9:30 AM" in the location's zone. */
    public static function bookingTime(CarbonImmutable $start, LocationCalendar $calendar): string
    {
        return $start->setTimezone($calendar->zone())->format('l, F j, Y \a\t g:i A');
    }

    /** "2:00 PM". */
    public static function time(BookingRequest $request): string
    {
        $time = substr((string) $request->preferred_time, 0, 5);

        return preg_match('/^\d{2}:\d{2}$/', $time) ? CarbonImmutable::createFromFormat('H:i', $time)->format('g:i A') : $time;
    }
}
