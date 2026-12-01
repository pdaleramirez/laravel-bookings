<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Pdaleramirez\LaravelBookings\Calendar\Google\GoogleClient;
use Pdaleramirez\LaravelBookings\Calendar\Google\GoogleSyncFailed;
use Pdaleramirez\LaravelBookings\Jobs\SyncBookingToGoogle;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Models\CalendarConnection;

/* The QA of the Google sync: races with delete, retries after a timeout, revoked access mid-sync, waiting
   behind another sync, and orphaned events after a reconnect. */

beforeEach(function () {
    Mail::fake();
    $this->actingAs(staff());
    config(['bookings.google.client_id' => 'test-client-id', 'bookings.google.client_secret' => 'test-client-secret']);
    $this->qaRoutes = [];
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        $key = $request->method().' '.strtok($request->url(), '?');

        foreach ($this->qaRoutes as $pattern => $response) {
            if (Str::is($pattern, $key)) {
                return $response instanceof Closure ? $response($request) : $response;
            }
        }

        return match (true) {
            Str::is('POST https://oauth2.googleapis.com/token', $key) => Http::response(['access_token' => 'test-access-token', 'refresh_token' => 'test-refresh', 'scope' => 'https://www.googleapis.com/auth/calendar.app.created openid email']),
            Str::is('GET https://openidconnect.googleapis.com/v1/userinfo', $key) => Http::response(['email' => 'calendar@example.test']),
            Str::is('GET https://www.googleapis.com/calendar/v3/calendars/*', $key) => Http::response(['id' => 'cal-1']),
            Str::is('POST https://www.googleapis.com/calendar/v3/calendars/*/events', $key) => Http::response(['id' => $request->data()['id'] ?? 'event-1']),
            Str::is('PATCH https://www.googleapis.com/calendar/v3/calendars/*/events/*', $key) => Http::response(['id' => basename(strtok($request->url(), '?'))]),
            Str::is('DELETE https://www.googleapis.com/calendar/v3/calendars/*/events/*', $key) => Http::response(null, 204),
            default => Http::response(null, 500),
        };
    });
    CalendarConnection::factory()->create(['status' => 'connected', 'account_email' => 'calendar@example.test', 'refresh_token' => 'test-refresh', 'calendar_id' => 'cal-1', 'connected_at' => now()]);
});

function qaSent(string $method, string $pattern): array
{
    return Http::recorded(fn (Request $request) => $request->method() === $method && Str::is($pattern, strtok($request->url(), '?')))->values()->all();
}

function qaAccept(BookingRequest $request): void
{
    test()->postJson("/api/v1/admin/bookings/{$request->ulid}/accept", ['date' => '2026-12-08', 'time' => '09:30', 'length_min' => 60, 'customer_id' => null])->assertOk();
}

it('deletes the event when the booking is deleted while its insert is in flight', function () {
    Queue::fake();
    $request = BookingRequest::factory()->create();
    qaAccept($request);
    $insert = Queue::pushed(SyncBookingToGoogle::class)->first();

    // Staff delete the booking while Google is still answering the insert.
    $this->qaRoutes['POST https://www.googleapis.com/calendar/v3/calendars/cal-1/events'] = function (Request $sent) use ($request) {
        test()->deleteJson("/api/v1/admin/bookings/{$request->ulid}")->assertNoContent();

        return Http::response(['id' => $sent->data()['id']]);
    };
    $insert->handle();

    Queue::assertPushed(SyncBookingToGoogle::class, 2);
    $this->qaRoutes = [];
    Queue::pushed(SyncBookingToGoogle::class)->last()->handle();

    $eventId = qaSent('POST', 'https://www.googleapis.com/calendar/v3/calendars/cal-1/events')[0][0]->data()['id'];

    expect(qaSent('DELETE', "https://www.googleapis.com/calendar/v3/calendars/cal-1/events/{$eventId}"))->toHaveCount(1)
        ->and(BookingRequest::withTrashed()->findOrFail($request->id)->booking()->withTrashed()->first()->google_event_id)->toBeNull();
});

it('creates one event when a timed-out insert is tried again', function () {
    Queue::fake();
    $request = BookingRequest::factory()->create();
    qaAccept($request);
    $job = Queue::pushed(SyncBookingToGoogle::class)->first();
    $job->withFakeQueueInteractions();
    $calls = 0;
    $sentIds = [];

    // The first insert reaches Google, but the answer times out; the second finds the event already there.
    $this->qaRoutes['POST https://www.googleapis.com/calendar/v3/calendars/cal-1/events'] = function (Request $sent) use (&$calls, &$sentIds) {
        $calls++;
        $sentIds[] = $sent->data()['id'];

        if ($calls === 1) {
            throw new ConnectionException('Operation timed out');
        }

        return Http::response(['error' => ['code' => 409, 'message' => 'The requested identifier already exists.']], 409);
    };

    expect(fn () => $job->handle())->toThrow(GoogleSyncFailed::class, 'network');

    $job->handle();

    $ids = array_values(array_unique($sentIds));
    $booking = $request->fresh()->booking;

    expect($sentIds)->toHaveCount(2)
        ->and($ids)->toHaveCount(1)
        ->and($ids[0])->toMatch('/^[a-v0-9]{5,1024}$/')
        ->and($booking->google_event_id)->toBe($ids[0])
        ->and($booking->google_sync_status)->toBe('ok')
        ->and(qaSent('PATCH', "https://www.googleapis.com/calendar/v3/calendars/cal-1/events/{$ids[0]}"))->toHaveCount(1);
});

it('asks to reconnect when the Calendar API answers 401, and fails the booking', function () {
    $this->qaRoutes['POST https://www.googleapis.com/calendar/v3/calendars/cal-1/events'] = Http::response(['error' => ['code' => 401]], 401);
    $request = BookingRequest::factory()->create();

    qaAccept($request);

    expect(CalendarConnection::query()->sole()->only(['status', 'last_error']))->toBe(['status' => 'needs_reconnect', 'last_error' => 'auth_revoked'])
        ->and($request->fresh()->booking->only(['google_sync_status', 'google_sync_error']))->toBe(['google_sync_status' => 'failed', 'google_sync_error' => 'auth_revoked']);
});

it('keeps waiting behind another sync of the same booking, and still runs after more than 30 s', function () {
    config(['bookings.queue.connection' => 'database', 'queue.connections.database.retry_after' => 600]);
    $request = BookingRequest::factory()->confirmed('2026-12-08 09:30')->create();
    $request->booking->update(['status' => 'cancelled', 'google_event_id' => 'event-9', 'google_sync_status' => 'pending']);
    $booking = $request->booking;

    SyncBookingToGoogle::dispatch($booking->id, $booking->owner_id);

    // Another sync of the same booking holds the overlap lock for a while.
    $lock = Cache::lock('laravel-queue-overlap:'.SyncBookingToGoogle::class.":bookings-google:{$booking->owner_id}:{$booking->id}", 600);
    expect($lock->get())->toBeTrue();

    foreach (range(1, 5) as $wait) {
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'bookings', '--once' => true, '--sleep' => 0])->assertSuccessful();
        $this->travel(11)->seconds();
    }

    expect(qaSent('DELETE', 'https://www.googleapis.com/calendar/v3/calendars/cal-1/events/event-9'))->toBe([]);

    $lock->release();
    $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'bookings', '--once' => true, '--sleep' => 0])->assertSuccessful();

    expect(qaSent('DELETE', 'https://www.googleapis.com/calendar/v3/calendars/cal-1/events/event-9'))->toHaveCount(1)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('stops after three real Google failures, however long it waited before', function () {
    $job = new SyncBookingToGoogle(1, 0);

    expect($job->maxExceptions)->toBe(3)
        ->and($job->backoff())->toBe([10, 60])
        ->and($job->retryUntil()->greaterThan(now()->addMinutes(5)))->toBeTrue();
});

it('re-queues the deletes a revoked grant stopped, once reconnected', function () {
    CalendarConnection::query()->update(['status' => 'needs_reconnect', 'last_error' => 'auth_revoked']);
    $orphan = BookingRequest::factory()->cancelled('2026-12-10 09:00')->create();
    $orphan->booking->update(['google_event_id' => 'event-orphan', 'google_sync_status' => 'failed', 'google_sync_error' => 'auth_revoked']);
    $url = $this->postJson('/api/v1/admin/integrations/google/connect')->assertOk()->json('data.redirect_url');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    $this->get("/api/v1/admin/integrations/google/callback?state={$query['state']}&code=test-code")->assertRedirect('/?google=connected');

    expect(qaSent('DELETE', 'https://www.googleapis.com/calendar/v3/calendars/cal-1/events/event-orphan'))->toHaveCount(1)
        ->and($orphan->fresh()->booking->google_event_id)->toBeNull();
});

it('keeps tokens and codes out of stack traces', function (string $method, string $parameter) {
    $attributes = collect((new ReflectionMethod(GoogleClient::class, $method))->getParameters())
        ->first(fn (ReflectionParameter $p) => $p->getName() === $parameter)
        ?->getAttributes(SensitiveParameter::class);

    expect($attributes)->toHaveCount(1);
})->with([
    ['exchange', 'code'],
    ['accessToken', 'refreshToken'],
    ['email', 'accessToken'],
    ['calendarExists', 'accessToken'],
    ['createCalendar', 'accessToken'],
    ['insertEvent', 'accessToken'],
    ['patchEvent', 'accessToken'],
    ['deleteEvent', 'accessToken'],
]);
