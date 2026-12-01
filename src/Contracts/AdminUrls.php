<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Contracts;

use Pdaleramirez\LaravelBookings\Models\BookingRequest;

/**
 * Links into the host's admin, sent to staff by email. Build them from trusted values (config, the
 * owner's own domain), never from the incoming request's Host header.
 */
interface AdminUrls
{
    /** The absolute URL of a booking request's page in the admin. */
    public function bookingRequest(BookingRequest $request): string;
}
