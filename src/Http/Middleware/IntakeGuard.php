<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Support\ApiResponse;
use Pdaleramirez\LaravelBookings\Support\BookingIntake;
use Pdaleramirez\LaravelBookings\Support\IntakeLimits;
use Pdaleramirez\LaravelBookings\Support\LocationCalendar;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the public request settles before validation: a honeypot hit passes straight to the
 * controller's decoy (logged with the owner only); no location answers 503; a replayed idempotency
 * key answers the first request; a visitor over the attempt limit answers 429. Every other request
 * counts as one attempt, valid or not.
 */
final class IntakeGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        if (filled($request->input('company'))) {
            Log::notice('bookings.honeypot', Bookings::logContext());

            return $next($request);
        }

        if (LocationCalendar::current() === null) {
            return ApiResponse::error(503, Bookings::message('no_location'), 'unavailable');
        }

        if ($earlier = BookingIntake::replay($request->input('idempotency_key'))) {
            return ApiResponse::requested($earlier->ulid, $earlier->reference);
        }

        // Counted before it is handled, so a parallel burst can't slip past.
        if ($seconds = IntakeLimits::countAttempt(IntakeLimits::ipHash((string) $request->ip()))) {
            return IntakeLimits::refusal($seconds);
        }

        return $next($request);
    }
}
