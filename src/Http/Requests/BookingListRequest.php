<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Pdaleramirez\LaravelBookings\Support\BookingStatus;

/** The bookings list and export filters. */
final class BookingListRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::in([...BookingStatus::ALL, 'all'])],
            'search' => ['sometimes', 'nullable', 'string', 'min:2', 'max:100'],
            'requested_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'requested_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:requested_from'],
            'slot_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'slot_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:slot_from'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function status(): string
    {
        return (string) $this->validated('status', BookingStatus::PENDING);
    }

    /** @return array<string, array{description: string, example: mixed}> fixed examples for API documentation */
    public function queryParameters(): array
    {
        return [
            'status' => ['description' => '`pending` (default), `confirmed`, `declined`, `cancelled` or `all`.', 'example' => 'pending'],
            'search' => ['description' => 'Reference, name, email or phone; at least 2 characters.', 'example' => 'Test'],
            'requested_from' => ['description' => 'Requested on or after this location-local date.', 'example' => '2026-12-01'],
            'requested_to' => ['description' => 'Requested on or before this location-local date.', 'example' => '2026-12-31'],
            'slot_from' => ['description' => 'A slot on or after this location-local date.', 'example' => '2026-12-01'],
            'slot_to' => ['description' => 'A slot on or before this location-local date.', 'example' => '2026-12-31'],
            'page' => ['description' => 'The page of results.', 'example' => 1],
            'per_page' => ['description' => 'Rows per page, 1–100 (default 25).', 'example' => 25],
        ];
    }
}
