<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Contracts\AdminUrls;
use Pdaleramirez\LaravelBookings\Contracts\AuditTrail;
use Pdaleramirez\LaravelBookings\Contracts\Settings;
use Pdaleramirez\LaravelBookings\Http\Requests\PublicBookingRequest;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Support\Mail\BookingMailer;
use Pdaleramirez\LaravelBookings\Values\BookableService;

/**
 * Stores a validated public request: the request with its consent record and reference, its
 * `requested` history row and the audit entry, in one transaction.
 */
final class BookingIntake
{
    use DetectsConcurrencyErrors;

    private const TRIES = 3;

    /** The owner's earlier request with this idempotency key, if any. */
    public static function replay(mixed $key): ?BookingRequest
    {
        return is_string($key) && Str::isUuid($key)
            ? Bookings::model('booking_request')::withTrashed()->where('idempotency_key', strtolower($key))->first()
            : null;
    }

    /**
     * The lock a request holds on its idempotency key, per owner, while it checks Turnstile and
     * stores, so a double submit waits for its twin and answers with it. It outlives Turnstile's
     * timeout and the storing retries.
     */
    public static function lock(string $key): Lock
    {
        return Cache::lock('bookings:intake:'.Bookings::ownerKey().':'.strtolower($key), 30);
    }

    /**
     * The stored request, or the one a simultaneous submit of the same key stored first (then
     * `wasRecentlyCreated` is false). Deadlocks and duplicate numbers are retried; when storing still
     * fails, IntakeUnavailable, with only the error's class logged.
     *
     * @throws IntakeUnavailable
     */
    public static function store(PublicBookingRequest $request, LocationCalendar $calendar, string $spamCheck): BookingRequest
    {
        $data = $request->validated();
        $location = $calendar->location;
        $settings = app(Settings::class);
        $service = $request->service();
        $model = Bookings::model('booking_request');

        for ($try = 1; ; $try++) {
            try {
                return (new $model)->getConnection()->transaction(function () use ($request, $data, $calendar, $location, $settings, $service, $spamCheck, $model) {
                    $booking = $model::query()->create([
                        'reference' => BookingReferences::next($calendar),
                        Bookings::column('location') => $location->id,
                        'name' => trim((string) $data['name']),
                        'email' => trim((string) $data['email']),
                        'phone' => filled($data['phone'] ?? null) ? trim((string) $data['phone']) : null,
                        'service_id' => $service?->key,
                        'service_name' => $service instanceof BookableService ? $service->name : (string) $settings->get('booking.consultation_label', $location),
                        'preferred_date' => $data['preferred_date'] ?? null,
                        'preferred_time' => LocationCalendar::clock((string) $data['preferred_time']),
                        'channel' => 'email',
                        'status' => BookingRequest::PENDING,
                        'consent_text' => (string) $settings->get('booking.consent_text', $location),
                        'consented_at' => now(),
                        'idempotency_key' => strtolower((string) $data['idempotency_key']),
                        'spam_check' => $spamCheck,
                        'ip_hash' => IntakeLimits::ipHash((string) $request->ip()),
                        'user_agent' => Str::limit((string) $request->userAgent(), 255, ''),
                    ]);

                    $event = Bookings::model('booking_event')::query()->create([
                        'booking_request_id' => $booking->getKey(),
                        'action' => 'requested',
                        'to_status' => BookingStatus::PENDING,
                        'email_status' => 'none',
                        'created_at' => $booking->created_at,
                    ]);

                    // The customer's and the location's emails go out once this commits.
                    app(BookingMailer::class)->requested($booking, $calendar, $event, app(AdminUrls::class)->bookingRequest($booking));

                    // A visitor's entry keeps no IP or user agent: the request holds only their hash.
                    app(AuditTrail::class)->record('booking.requested', $booking, ['reference' => $booking->reference, 'spam_check' => $spamCheck], recordClient: false);

                    return $booking;
                });
            } catch (UniqueConstraintViolationException $e) {
                // The same key sent twice at once: the other request won; answer with it.
                if ($replay = self::replay($data['idempotency_key'])) {
                    return $replay;
                }

                // Two requests took the same number at once: number again.
                self::giveUpAfter($try, $e);
            } catch (QueryException|DeadlockException $e) {
                // Two first requests of a month can deadlock on the empty number range: try again.
                (new self)->causedByConcurrencyError($e) ? self::giveUpAfter($try, $e) : self::giveUp($e);
            }
        }
    }

    private static function giveUpAfter(int $try, QueryException|DeadlockException $e): void
    {
        if ($try >= self::TRIES) {
            self::giveUp($e);
        }
    }

    private static function giveUp(QueryException|DeadlockException $e): never
    {
        Log::error('Booking request not stored', Bookings::logContext(['exception' => $e::class, 'code' => $e->getCode()]));

        throw new IntakeUnavailable('The booking request could not be stored.');
    }
}
