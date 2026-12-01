<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The confirmed bookings of one location-local day. */
final class BookingDayRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'except' => ['sometimes', 'nullable', 'string', 'max:26'],
        ];
    }

    /** @return array<string, array{description: string, example: mixed}> fixed examples for API documentation */
    public function queryParameters(): array
    {
        return [
            'date' => ['description' => 'The location-local day.', 'example' => '2026-12-08'],
            'except' => ['description' => 'A booking `id` to leave out (the one being moved).', 'example' => null],
        ];
    }
}
