<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Contracts\Locations;
use Pdaleramirez\LaravelBookings\Models\Booking;

/** @extends Factory<Booking> */
class BookingFactory extends Factory
{
    protected $model = Booking::class;

    public function definition(): array
    {
        $starts = now()->addDay()->startOfHour();

        return [
            Bookings::column('location') => app(Locations::class)->current()?->id ?? 1,
            Bookings::column('customer') => fn () => Bookings::model('customer')::factory()->create()->getKey(),
            'starts_at' => $starts,
            'ends_at' => $starts->copy()->addHour(),
            'status' => Booking::CONFIRMED,
            'source' => 'website',
            'confirmed_at' => now(),
            'google_sync_status' => 'off',
            'ics_uid' => 'booking-'.Str::lower((string) Str::ulid()).'@example.test',
        ];
    }
}
