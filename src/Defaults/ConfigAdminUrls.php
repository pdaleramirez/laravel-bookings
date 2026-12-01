<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Defaults;

use Pdaleramirez\LaravelBookings\Contracts\AdminUrls;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;

/** `bookings.mail.admin_url` on `bookings.mail.admin_base_url`, else on `app.url`. */
final class ConfigAdminUrls implements AdminUrls
{
    public function bookingRequest(BookingRequest $request): string
    {
        $path = str_replace('{id}', (string) $request->ulid, (string) config('bookings.mail.admin_url', '/admin/bookings/{id}'));

        if (preg_match('#^https?://#i', $path) === 1) {
            return $path;
        }

        $base = (string) (config('bookings.mail.admin_base_url') ?: config('app.url'));

        return rtrim($base, '/').'/'.ltrim($path, '/');
    }
}
