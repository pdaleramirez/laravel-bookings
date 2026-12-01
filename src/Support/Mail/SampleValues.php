<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support\Mail;

use Pdaleramirez\LaravelBookings\Support\LocationCalendar;
use Pdaleramirez\LaravelBookings\Values\Location;
use Pdaleramirez\LaravelBookings\Values\Sender;

/**
 * The placeholder values of a test email: `bookings.templates.sample` (name, service, reference), the location
 * and sender, and a booking tomorrow at 9:30 local (moved from today at 9:30).
 */
final class SampleValues
{
    /** @return array<string, string> */
    public static function for(?LocationCalendar $calendar, Sender $sender): array
    {
        $calendar ??= new LocationCalendar(new Location(0, (string) config('app.name'), LocationCalendar::fallbackZone()));
        $sample = (array) config('bookings.templates.sample', []);
        $today = $calendar->today()->setTime(9, 30);
        $tomorrow = $today->addDay();

        return [
            'customer_name' => (string) ($sample['customer_name'] ?? 'Test Customer'),
            'service' => RequestValues::service((string) ($sample['service'] ?? 'Test service')),
            'reference' => (string) ($sample['reference'] ?? 'BK-0000-0000'),
            'preferred_schedule' => $tomorrow->format('F j, Y').', '.$tomorrow->format('g:i A'),
            'location_name' => $calendar->location->name,
            'location_address' => (string) $calendar->location->address,
            'location_phone' => (string) $calendar->location->phone,
            'sender_name' => (string) $sender->name,
            'booking_time' => RequestValues::bookingTime($tomorrow->utc(), $calendar),
            'previous_booking_time' => RequestValues::bookingTime($today->utc(), $calendar),
        ];
    }
}
