<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Support\BookingStatus;
use Pdaleramirez\LaravelBookings\Support\LocationCalendar;
use Pdaleramirez\LaravelBookings\Support\ServiceLookup;

/**
 * A request in the admin list. Load `booking` and `latestEvent` first. Times are UTC; `timezone` is the
 * location's.
 *
 * @mixin BookingRequest
 */
class BookingListResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var BookingRequest $booking */
        $booking = $this->resource;
        $scheduled = $booking->booking;

        return [
            'id' => $booking->ulid,
            'reference' => $booking->reference,
            'status' => BookingStatus::of($booking),
            'name' => $booking->name,
            'email' => $booking->email,
            'phone' => $booking->phone,
            'service' => ['id' => app(ServiceLookup::class)->find($booking->service_id)?->publicId, 'name' => $booking->service_name],
            'preferred_date' => $booking->preferred_date?->toDateString(),
            'preferred_time' => $booking->preferred_time === null ? null : substr((string) $booking->preferred_time, 0, 5),
            'requested_at' => $booking->created_at?->toIso8601ZuluString(),
            'slot' => $scheduled === null ? null : [
                'starts_at' => $scheduled->starts_at->toIso8601ZuluString(),
                'ends_at' => $scheduled->ends_at->toIso8601ZuluString(),
                'length_min' => $scheduled->lengthMinutes(),
            ],
            'google_sync_status' => $scheduled?->google_sync_status,
            'email_status' => $booking->latestEvent?->email_status,
            'timezone' => LocationCalendar::of($booking)->zone(),
        ];
    }
}
