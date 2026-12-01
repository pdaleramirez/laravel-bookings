<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Http\Requests;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Pdaleramirez\LaravelBookings\Bookings;

/**
 * Accept and reschedule: a location-local date and time not in the past, a length of 5–480 minutes and
 * an optional note to the customer; accept also names the customer (one of this owner's, or null for a
 * new one), and a reschedule must change the start.
 */
final class BookingSlotRequest extends FormRequest
{
    use ResolvesBooking;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d', $this->notPast(...)],
            'time' => ['required', 'date_format:H:i'],
            'length_min' => ['required', 'integer', 'min:5', 'max:480'],
            'note_to_customer' => ['sometimes', 'nullable', 'string', 'max:1000'],
            ...($this->isAccept() ? ['customer_id' => ['present', 'nullable', 'string', $this->knownCustomer(...)]] : []),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'length_min.min' => Bookings::message('length'),
            'length_min.max' => Bookings::message('length'),
            'customer_id.*' => Bookings::message('customer'),
        ];
    }

    /** @return list<callable(Validator): void> reschedule: the same start is no change */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $current = $this->booking()->booking?->starts_at;

            if ($this->isAccept() || $current === null || $validator->errors()->hasAny(['date', 'time'])) {
                return;
            }

            $start = $this->calendar()->instant((string) $this->input('date'), (string) $this->input('time'));

            if ($start !== null && $start->equalTo($current)) {
                $validator->errors()->add('time', Bookings::message('same_time'));
            }
        }];
    }

    public function isAccept(): bool
    {
        return str_ends_with($this->path(), '/accept');
    }

    /** The booking's start as a UTC instant (validated). */
    public function startsAt(): CarbonImmutable
    {
        return $this->calendar()->instant((string) $this->validated('date'), (string) $this->validated('time'));
    }

    /** @return array<string, array{description: string, example: mixed}> fixed examples for API documentation */
    public function bodyParameters(): array
    {
        return [
            'date' => ['description' => 'The location-local date of the booking.', 'example' => '2026-12-08'],
            'time' => ['description' => 'The location-local start, 24-hour "HH:MM"; not in the past.', 'example' => '09:30'],
            'length_min' => ['description' => 'The length in minutes, 5–480.', 'example' => 60],
            'note_to_customer' => ['description' => 'Added to the customer\'s email.', 'example' => null],
            'customer_id' => ['description' => 'Accept only: a customer `id`, or null to create a new customer.', 'example' => null],
        ];
    }

    private function notPast(string $attribute, mixed $value, Closure $fail): void
    {
        $time = $this->input('time');

        if (! is_string($value) || ! is_string($time) || ! preg_match('/^\d{2}:\d{2}$/', $time)) {
            return;
        }

        $start = $this->calendar()->instant($value, $time);

        if ($start !== null && $start->isPast()) {
            $fail(Bookings::message('time_past'));
        }
    }

    private function knownCustomer(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value !== null && ! Bookings::model('customer')::query()->where('ulid', strtolower((string) $value))->exists()) {
            $fail(Bookings::message('customer'));
        }
    }
}
