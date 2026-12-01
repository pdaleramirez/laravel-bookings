<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Models\BookingEvent;

/** @extends Factory<BookingEvent> */
class BookingEventFactory extends Factory
{
    protected $model = BookingEvent::class;

    public function definition(): array
    {
        return [
            'booking_request_id' => fn () => Bookings::model('booking_request')::factory()->create()->getKey(),
            'action' => 'requested',
            'from_status' => null,
            'to_status' => 'pending',
            'email_status' => 'none',
            'created_at' => now(),
        ];
    }
}
