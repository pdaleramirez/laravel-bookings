<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Http\Requests;

use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Support\BookingLookup;
use Pdaleramirez\LaravelBookings\Support\LocationCalendar;

/**
 * For form requests on /admin/bookings/{booking}/…: the request is found (404 for another owner's)
 * before the body is validated.
 */
trait ResolvesBooking
{
    private ?BookingRequest $booking = null;

    public function booking(): BookingRequest
    {
        return $this->booking ??= BookingLookup::find($this->route('booking'));
    }

    protected function prepareForValidation(): void
    {
        $this->booking();
    }

    protected function calendar(): LocationCalendar
    {
        return LocationCalendar::of($this->booking());
    }
}
