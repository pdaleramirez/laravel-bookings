<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Database\Factories;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Contracts\Locations;
use Pdaleramirez\LaravelBookings\Models\Booking;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;

/**
 * A pending request at the current location. States: confirmed, cancelled (with a booking) and
 * declined. Times are location-local.
 *
 * @extends Factory<BookingRequest>
 */
class BookingRequestFactory extends Factory
{
    protected $model = BookingRequest::class;

    public function definition(): array
    {
        return [
            'reference' => 'FX-'.now()->format('ym').'-'.sprintf('%04d', fake()->unique()->numberBetween(1, 9999)),
            Bookings::column('location') => app(Locations::class)->current()?->id ?? 1,
            'name' => 'Test Customer',
            'email' => 'customer@example.test',
            'phone' => '+1 555 000 0000',
            'service_id' => null,
            'service_name' => 'Consultation',
            'preferred_date' => null,
            'preferred_time' => '10:00',
            'channel' => 'email',
            'status' => BookingRequest::PENDING,
            'consent_text' => 'I agree to be contacted about this test request.',
            'consented_at' => now(),
            'idempotency_key' => (string) Str::uuid(),
            'spam_check' => 'off',
        ];
    }

    public function declined(): static
    {
        return $this->state(fn () => ['status' => BookingRequest::DECLINED, 'decided_at' => now(), 'decline_reason' => 'Fully booked']);
    }

    public function confirmed(string $start = '2026-12-08 09:30', int $length = 60): static
    {
        return $this->accepted($start, $length, Booking::CONFIRMED);
    }

    public function cancelled(string $start = '2026-12-08 09:30', int $length = 60): static
    {
        return $this->accepted($start, $length, Booking::CANCELLED);
    }

    private function accepted(string $start, int $length, string $status): static
    {
        return $this->state(fn () => ['status' => BookingRequest::ACCEPTED, 'decided_at' => now()])
            ->afterCreating(function (BookingRequest $request) use ($start, $length, $status) {
                $zone = app(Locations::class)->current()?->timezone ?? (string) config('app.timezone');
                $starts = CarbonImmutable::parse($start, $zone)->utc();
                $customer = $request->getAttribute(Bookings::column('customer'))
                    ?? Bookings::model('customer')::factory()->create(['first_name' => 'Test', 'last_name' => 'Customer'])->getKey();

                $booking = Bookings::model('booking')::factory()->create([
                    Bookings::column('location') => $request->locationKey(),
                    Bookings::column('customer') => $customer,
                    'starts_at' => $starts,
                    'ends_at' => $starts->addMinutes($length),
                    'status' => $status,
                    'confirmed_at' => now(),
                    'cancelled_at' => $status === Booking::CANCELLED ? now() : null,
                    'cancel_reason' => $status === Booking::CANCELLED ? 'Customer asked' : null,
                ]);

                $request->forceFill([Bookings::column('customer') => $customer, Bookings::column('booking') => $booking->getKey()])->save();
            });
    }
}
