<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Pdaleramirez\LaravelBookings\Bookings;

/**
 * Decline and cancel: an internal reason, never emailed, and an optional note to the customer.
 */
final class BookingDecisionRequest extends FormRequest
{
    use ResolvesBooking;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
            'note_to_customer' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['reason.required' => Bookings::message('reason')];
    }

    /** @return array<string, array{description: string, example: mixed}> fixed examples for API documentation */
    public function bodyParameters(): array
    {
        return [
            'reason' => ['description' => 'Internal, 1–500 characters; never emailed.', 'example' => 'Fully booked that day'],
            'note_to_customer' => ['description' => 'Added to the customer\'s email.', 'example' => 'Please choose another day.'],
        ];
    }
}
