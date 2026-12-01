<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Http\Controllers\Public;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\Unauthenticated;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Http\Requests\PublicBookingRequest;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Support\ApiResponse;
use Pdaleramirez\LaravelBookings\Support\BookingIntake;
use Pdaleramirez\LaravelBookings\Support\BookingReferences;
use Pdaleramirez\LaravelBookings\Support\IntakeLimits;
use Pdaleramirez\LaravelBookings\Support\IntakeUnavailable;
use Pdaleramirez\LaravelBookings\Support\LocationCalendar;
use Pdaleramirez\LaravelBookings\Support\Turnstile;

/**
 * The public booking request. The envelope (PublicIntake), the location, replays and the attempt limit
 * (IntakeGuard) are settled before validation; then, holding a lock on the idempotency key, the
 * stored-request limits, Turnstile and the store.
 */
#[Group('Bookings: public', 'The website\'s booking form.')]
final class BookingRequestController extends Controller
{
    /** Seconds a double submit waits for its twin: Turnstile's timeout plus storing, with room to spare. */
    private const LOCK_WAIT = 10;

    #[Endpoint('Request a visit', 'Stores a pending booking request and emails the visitor and the location. No session, no cookie, `Cache-Control: no-store`. JSON only (415), at most 8 KB (413).')]
    #[Unauthenticated]
    #[Response(status: 201, content: '{"data": {"id": "01jeb2c3d4e5f6g7h8j9k0m1n2", "reference": "BK-2612-0042", "status": "pending"}}')]
    #[Response(status: 422, description: 'A field is invalid, or Turnstile refused the visitor (`code: turnstile_failed`).', content: '{"message": "Please choose a time from the list.", "errors": {"preferred_time": ["Please choose a time from the list."]}}')]
    #[Response(status: 429, content: '{"message": "Too many requests. Please try again later.", "code": "rate_limited", "retry_after": 3600}')]
    #[Response(status: 503, description: 'The location takes no requests right now, or the request couldn\'t be stored; nothing was kept.', content: '{"message": "Requests can\'t be sent right now. Please try again later.", "code": "unavailable"}')]
    public function store(PublicBookingRequest $request): JsonResponse
    {
        $calendar = $request->calendar();

        // A filled honeypot gets the same answer as a real request; nothing is kept or counted.
        if ($request->isHoneypot()) {
            return ApiResponse::requested(Str::lower((string) Str::ulid()), BookingReferences::decoy($calendar));
        }

        // IntakeGuard answered 503 already when there is no location.
        $ipHash = IntakeLimits::ipHash((string) $request->ip());
        $key = (string) $request->validated('idempotency_key');

        try {
            return BookingIntake::lock($key)->block(self::LOCK_WAIT, fn () => $this->handle($request, $calendar, $ipHash, $key));
        } catch (LockTimeoutException) {
            // The twin is still at it: answer it if it finished just now, else ask the visitor to retry.
            return ($earlier = BookingIntake::replay($key)) ? $this->replayed($earlier, $ipHash) : $this->unavailable();
        }
    }

    /** Runs while holding the lock on the idempotency key, so a double submit is handled once. */
    private function handle(PublicBookingRequest $request, LocationCalendar $calendar, string $ipHash, string $key): JsonResponse
    {
        // The twin of a double submit, stored while this one waited for the lock.
        if ($earlier = BookingIntake::replay($key)) {
            return $this->replayed($earlier, $ipHash);
        }

        // Reserved before storing, so a parallel burst can't slip past.
        if ($seconds = IntakeLimits::reserveStored($ipHash)) {
            return IntakeLimits::refusal($seconds);
        }

        $stored = false;

        try {
            $spamCheck = Turnstile::check($request->validated('turnstile_token'), (string) $request->ip(), $request->getHost());

            if ($spamCheck === Turnstile::FAILED) {
                // A double submit whose twin was stored meanwhile: its token was already used.
                if ($earlier = BookingIntake::replay($key)) {
                    return $this->replayed($earlier, $ipHash);
                }

                return ApiResponse::error(422, Bookings::message('turnstile_failed'), 'turnstile_failed');
            }

            try {
                $booking = BookingIntake::store($request, $calendar, $spamCheck);
            } catch (IntakeUnavailable) {
                return $this->unavailable();
            }

            // A simultaneous submit of the same key stored it first: a replay, which counts against nothing.
            if (! $booking->wasRecentlyCreated) {
                return $this->replayed($booking, $ipHash);
            }

            $stored = true;

            return ApiResponse::requested($booking->ulid, $booking->reference);
        } finally {
            // Given back whenever nothing was stored, whatever went wrong, so failures can't use up the limits.
            if (! $stored) {
                IntakeLimits::releaseStored($ipHash);
            }
        }
    }

    /** A replay answers the first request and counts against nothing, not even as an attempt. */
    private function replayed(BookingRequest $earlier, string $ipHash): JsonResponse
    {
        IntakeLimits::releaseAttempt($ipHash);

        return ApiResponse::requested($earlier->ulid, $earlier->reference);
    }

    private function unavailable(): JsonResponse
    {
        return ApiResponse::error(503, Bookings::message('unavailable'), 'unavailable');
    }
}
