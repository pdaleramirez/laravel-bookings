<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Calendar\Google;

use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Contracts\AdminUrls;
use Pdaleramirez\LaravelBookings\Jobs\SyncBookingToGoogle;
use Pdaleramirez\LaravelBookings\Models\Booking;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Models\CalendarConnection;
use Pdaleramirez\LaravelBookings\Support\LocationCalendar;
use Pdaleramirez\LaravelBookings\Support\Mail\RequestValues;

/**
 * An owner's Google Calendar: its connection, queuing a booking's sync, and the sync itself. The database is
 * the truth: confirmed bookings are inserted or patched, cancelled and deleted ones removed.
 */
final class GoogleCalendar
{
    public function __construct(private readonly GoogleClient $client) {}

    /** The current owner's connection, if any. */
    public function connection(): ?CalendarConnection
    {
        return Bookings::model('calendar_connection')::query()->where('provider', CalendarConnection::GOOGLE)->first();
    }

    public function connected(): bool
    {
        return $this->connection()?->status === 'connected';
    }

    /**
     * Marks $booking `pending` and queues its sync (after commit), when the owner is connected, or always
     * with $force (a retry: the job then settles the status).
     */
    public function queue(Booking $booking, bool $force = false): bool
    {
        if (! $force && ! $this->connected()) {
            return false;
        }

        $booking->forceFill(['google_sync_status' => 'pending'])->save();
        SyncBookingToGoogle::dispatch($booking->getKey(), $booking->getAttribute(Bookings::column('owner')) ?? Bookings::ownerKey());

        return true;
    }

    /**
     * Brings Google in line with the booking as it is now.
     *
     * @throws GoogleSyncFailed
     */
    public function sync(int $bookingId, int|string $owner): void
    {
        $booking = Bookings::model('booking')::query()->withoutGlobalScope('bookings.owner')->withTrashed()
            ->where(Bookings::column('owner'), $owner)->find($bookingId);

        if ($booking === null) {
            return;
        }

        $connection = Bookings::model('calendar_connection')::query()->withoutGlobalScope('bookings.owner')
            ->where(Bookings::column('owner'), $owner)->where('provider', CalendarConnection::GOOGLE)->first();

        if ($connection === null || $connection->status !== 'connected') {
            $booking->forceFill($connection?->status === 'needs_reconnect'
                ? ['google_sync_status' => 'failed', 'google_sync_error' => GoogleSyncFailed::AUTH_REVOKED]
                : ['google_sync_status' => 'off'])->save();

            return;
        }

        // A connection still being set up (no token or calendar yet) can't sync: the booking waits.
        if (blank($connection->refresh_token) || blank($connection->calendar_id)) {
            return;
        }

        try {
            $this->push($booking, $connection);
        } catch (GoogleSyncFailed $e) {
            // Google refused the grant, on the refresh or on any call: reconnect needed, no point retrying.
            if ($e->code() === GoogleSyncFailed::AUTH_REVOKED) {
                $this->needsReconnect($connection, $owner);
            }

            throw $e;
        }
    }

    /** The booking's event id in Google, derived from its ULID: base32hex (here hex), so a retry can't duplicate it. */
    public static function eventId(Booking $booking): string
    {
        return bin2hex(strtolower((string) $booking->ulid));
    }

    /** @throws GoogleSyncFailed */
    private function push(Booking $booking, CalendarConnection $connection): void
    {
        $token = $this->client->accessToken((string) $connection->refresh_token);
        $request = $booking->bookingRequest()->withoutGlobalScope('bookings.owner')->withTrashed()->first();
        $calendarId = (string) $connection->calendar_id;

        if ($booking->trashed() || $request === null || $request->trashed() || $booking->status === Booking::CANCELLED) {
            // With no stored id, an insert that timed out may still have created the event under the booking's
            // own id: delete that one (a 404 or 410 counts as done).
            $this->client->deleteEvent($token, $calendarId, filled($booking->google_event_id) ? (string) $booking->google_event_id : self::eventId($booking));

            $this->succeeded($booking, null);

            return;
        }

        $event = $this->event($booking, $request);

        if (filled($booking->google_event_id)) {
            try {
                $this->succeeded($booking, $this->client->patchEvent($token, $calendarId, (string) $booking->google_event_id, $event));

                return;
            } catch (GoogleSyncFailed $e) {
                // Deleted in Google: add it again.
                if ($e->code() !== GoogleSyncFailed::NOT_FOUND) {
                    throw $e;
                }
            }
        }

        $this->succeeded($booking, $this->insert($token, $calendarId, $event, self::eventId($booking)));
    }

    /**
     * Inserts the event under its own id. When Google already has that id (an earlier try that timed out after
     * Google created it, or the event deleted in Google), the event is patched back instead.
     *
     * @param  array<string, mixed>  $event
     */
    private function insert(#[\SensitiveParameter] string $token, string $calendarId, array $event, string $eventId): string
    {
        try {
            return $this->client->insertEvent($token, $calendarId, ['id' => $eventId, ...$event]);
        } catch (GoogleSyncFailed $e) {
            if ($e->code() !== GoogleSyncFailed::CONFLICT) {
                throw $e;
            }
        }

        try {
            return $this->client->patchEvent($token, $calendarId, $eventId, $event);
        } catch (GoogleSyncFailed $e) {
            // The id is taken by an event Google won't give back: add a new one under Google's own id.
            if ($e->code() !== GoogleSyncFailed::NOT_FOUND) {
                throw $e;
            }
        }

        return $this->client->insertEvent($token, $calendarId, $event);
    }

    /** After the last try: the code only, never Google's text. */
    public function failed(int $bookingId, int|string $owner, string $code): void
    {
        Bookings::model('booking')::query()->withoutGlobalScope('bookings.owner')->withTrashed()
            ->where(Bookings::column('owner'), $owner)->whereKey($bookingId)
            ->update(['google_sync_status' => 'failed', 'google_sync_error' => $code]);
    }

    /** Google refused the token: the owner must connect again, and every waiting sync fails. */
    private function needsReconnect(CalendarConnection $connection, int|string $owner): void
    {
        $connection->forceFill(['status' => 'needs_reconnect', 'last_error' => GoogleSyncFailed::AUTH_REVOKED])->save();

        Bookings::model('booking')::query()->withoutGlobalScope('bookings.owner')->withTrashed()
            ->where(Bookings::column('owner'), $owner)->where('google_sync_status', 'pending')
            ->update(['google_sync_status' => 'failed', 'google_sync_error' => GoogleSyncFailed::AUTH_REVOKED]);
    }

    private function succeeded(Booking $booking, ?string $eventId): void
    {
        $booking->forceFill([
            'google_event_id' => $eventId,
            'google_sync_status' => 'ok',
            'google_sync_error' => null,
            'google_synced_at' => now(),
        ])->save();
    }

    /**
     * The event: the service and the customer's contact details, the admin link, the slot in the location's
     * zone and the request's id. Never notes, reasons or attendees.
     *
     * @return array<string, mixed>
     */
    private function event(Booking $booking, BookingRequest $request): array
    {
        $zone = LocationCalendar::of($request)->zone();
        $service = RequestValues::service((string) $request->service_name);
        $t = fn (string $key, array $replace = []) => (string) __("bookings::mail.google.{$key}", $replace);

        return [
            'summary' => $t('summary', ['service' => $service, 'name' => $request->name]),
            'description' => implode("\n", array_filter([
                $t('service', ['value' => $service]),
                $t('name', ['value' => $request->name]),
                filled($request->email) ? $t('email', ['value' => $request->email]) : null,
                filled($request->phone) ? $t('phone', ['value' => $request->phone]) : null,
                app(AdminUrls::class)->bookingRequest($request),
            ])),
            'start' => ['dateTime' => $booking->starts_at->setTimezone($zone)->toIso8601String(), 'timeZone' => $zone],
            'end' => ['dateTime' => $booking->ends_at->setTimezone($zone)->toIso8601String(), 'timeZone' => $zone],
            'extendedProperties' => ['private' => ['booking_id' => (string) $request->ulid]],
            // Restores an event deleted in Google when it is patched back.
            'status' => 'confirmed',
        ];
    }
}
