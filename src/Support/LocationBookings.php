<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Models\Booking;

/**
 * A location's confirmed bookings: those starting on a location-local day (the day view, the summary, a
 * booking's same day) and those overlapping a slot (clashes). Each is
 * {id, reference, name, [service,] starts_at, ends_at[, timezone]}, with the request's ULID as `id`.
 */
final class LocationBookings
{
    /** @return list<array<string, mixed>> */
    public static function on(LocationCalendar $calendar, string $date, ?string $exceptUlid = null, bool $withService = false, bool $withZone = false): array
    {
        $from = $calendar->instant($date, '00:00');
        $next = CarbonImmutable::createFromFormat('!Y-m-d', $date, $calendar->zone());
        // The next local midnight: a day is 23 or 25 hours long on a daylight-saving change.
        $to = ! $next instanceof CarbonImmutable ? null : $calendar->instant($next->addDay()->format('Y-m-d'), '00:00');

        if ($from === null || $to === null) {
            return [];
        }

        return self::present(
            self::confirmedAt($calendar->location->id)->where('starts_at', '>=', $from)->where('starts_at', '<', $to),
            $exceptUlid,
            $withService,
            $withZone ? $calendar->zone() : null,
        );
    }

    /** @return list<array<string, mixed>> the other confirmed bookings at $booking's location that overlap it */
    public static function overlapping(Booking $booking, string $exceptUlid): array
    {
        return self::present(
            self::confirmedAt($booking->locationKey())
                ->whereKeyNot($booking->getKey())
                ->where('starts_at', '<', $booking->ends_at)
                ->where('ends_at', '>', $booking->starts_at),
            $exceptUlid,
        );
    }

    /** @return Builder<Booking> */
    private static function confirmedAt(int|string|null $location): Builder
    {
        return Bookings::model('booking')::query()
            ->with('bookingRequest')
            ->where(Bookings::column('location'), $location)
            ->where('status', Booking::CONFIRMED);
    }

    /**
     * @param  Builder<Booking>  $query
     * @return list<array<string, mixed>>
     */
    private static function present(Builder $query, ?string $exceptUlid, bool $withService = false, ?string $zone = null): array
    {
        $except = $exceptUlid === null ? null : strtolower($exceptUlid);

        return $query->orderBy('starts_at')->orderBy('id')->get()
            ->filter(fn (Booking $booking) => $booking->bookingRequest !== null && $booking->bookingRequest->ulid !== $except)
            ->map(fn (Booking $booking) => [
                'id' => $booking->bookingRequest->ulid,
                'reference' => $booking->bookingRequest->reference,
                'name' => $booking->bookingRequest->name,
                ...($withService ? ['service' => $booking->bookingRequest->service_name] : []),
                'starts_at' => $booking->starts_at->toIso8601ZuluString(),
                'ends_at' => $booking->ends_at->toIso8601ZuluString(),
                ...($zone !== null ? ['timezone' => $zone] : []),
            ])
            ->values()
            ->all();
    }
}
