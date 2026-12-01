<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Pdaleramirez\LaravelBookings\Calendar\Google\GoogleCalendar;
use Pdaleramirez\LaravelBookings\Jobs\SyncBookingToGoogle;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Models\CalendarConnection;

/* The re-check of the Google sync: a worker that was away a long time, and an event a timed-out insert left. */

beforeEach(function () {
    Mail::fake();
    $this->actingAs(staff());
    config(['bookings.google.client_id' => 'test-client-id', 'bookings.google.client_secret' => 'test-client-secret']);
    $this->deleteStatus = 204;
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        $key = $request->method().' '.strtok($request->url(), '?');

        return match (true) {
            Str::is('POST https://oauth2.googleapis.com/token', $key) => Http::response(['access_token' => 'test-access-token']),
            Str::is('DELETE https://www.googleapis.com/calendar/v3/calendars/*/events/*', $key) => Http::response($this->deleteStatus === 204 ? null : ['error' => ['code' => $this->deleteStatus]], $this->deleteStatus),
            default => Http::response(null, 500),
        };
    });
    CalendarConnection::factory()->create(['status' => 'connected', 'account_email' => 'calendar@example.test', 'refresh_token' => 'test-refresh', 'calendar_id' => 'cal-1', 'connected_at' => now()]);
});

function recheckDeletes(string $eventId): int
{
    return Http::recorded(fn (Request $request) => $request->method() === 'DELETE' && Str::endsWith(strtok($request->url(), '?'), "/events/{$eventId}"))->count();
}

it('still runs a sync whose worker first picks it up 30 minutes later', function () {
    config(['bookings.queue.connection' => 'database', 'queue.connections.database.retry_after' => 600]);
    $request = BookingRequest::factory()->confirmed('2026-12-08 09:30')->create();
    $request->booking->update(['status' => 'cancelled', 'google_event_id' => 'event-late', 'google_sync_status' => 'pending']);

    SyncBookingToGoogle::dispatch($request->booking->id, $request->booking->owner_id);
    $this->travel(30)->minutes();

    $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'bookings', '--once' => true, '--sleep' => 0])->assertSuccessful();

    expect(recheckDeletes('event-late'))->toBe(1)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('deletes the event a timed-out insert may have left under the booking\'s own id', function () {
    $request = BookingRequest::factory()->confirmed('2026-12-08 09:30')->create();
    $booking = $request->booking;
    $booking->update(['status' => 'cancelled', 'google_event_id' => null, 'google_sync_status' => 'failed', 'google_sync_error' => 'network']);
    $booking->update(['google_sync_status' => 'pending']);

    (new SyncBookingToGoogle($booking->id, $booking->owner_id))->handle();

    expect(recheckDeletes(GoogleCalendar::eventId($booking)))->toBe(1)
        ->and($booking->fresh()->google_sync_status)->toBe('ok');
});

it('counts a missing derived event as deleted', function () {
    $this->deleteStatus = 404;
    $request = BookingRequest::factory()->confirmed('2026-12-08 09:30')->create();
    $booking = $request->booking;
    $booking->update(['status' => 'cancelled', 'google_event_id' => null, 'google_sync_status' => 'pending']);

    (new SyncBookingToGoogle($booking->id, $booking->owner_id))->handle();

    expect(recheckDeletes(GoogleCalendar::eventId($booking)))->toBe(1)
        ->and($booking->fresh()->google_sync_status)->toBe('ok');
});
