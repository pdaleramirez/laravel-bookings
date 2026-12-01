<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Pdaleramirez\LaravelBookings\Calendar\Google\GoogleSyncFailed;
use Pdaleramirez\LaravelBookings\Contracts\AuditTrail;
use Pdaleramirez\LaravelBookings\Jobs\SyncBookingToGoogle;
use Pdaleramirez\LaravelBookings\Models\Booking;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Models\CalendarConnection;
use Pdaleramirez\LaravelBookings\Tests\Fixtures\RecordingAuditTrail;

/* Google Calendar: connecting an account, the calendar, and the one-way sync of confirmed bookings. */

const GOOGLE_TOKEN = 'test-refresh-token-value';

const GOOGLE_SCOPES = 'https://www.googleapis.com/auth/calendar.app.created openid email';

beforeEach(function () {
    Mail::fake();
    $this->actingAs($this->staff = staff());
    app()->instance(AuditTrail::class, $this->audit = new RecordingAuditTrail);
    config(['bookings.google.client_id' => 'test-client-id', 'bookings.google.client_secret' => 'test-client-secret']);
    $this->logged = [];
    $this->googleFaked = false;
    $this->googleRoutes = [];
    Event::listen(MessageLogged::class, fn (MessageLogged $e) => $this->logged[] = $e->message.' '.json_encode($e->context));
});

/**
 * Google, faked: each route is "METHOD url-pattern" => a response (or a closure taking the request). Anything
 * else is answered like Google would for a fresh account. Calling it again replaces the routes.
 */
function fakeGoogle(array $routes = []): void
{
    $test = test();
    $test->googleRoutes = $routes;

    if ($test->googleFaked) {
        return;
    }

    $test->googleFaked = true;
    Http::preventStrayRequests();
    Http::fake(function (Request $request) use ($test) {
        $key = $request->method().' '.strtok($request->url(), '?');

        foreach ($test->googleRoutes as $pattern => $response) {
            if (Str::is($pattern, $key)) {
                return $response instanceof Closure ? $response($request) : $response;
            }
        }

        return match (true) {
            Str::is('POST https://oauth2.googleapis.com/token', $key) => Http::response(['access_token' => 'test-access-token', 'expires_in' => 3600, 'refresh_token' => GOOGLE_TOKEN, 'scope' => GOOGLE_SCOPES, 'token_type' => 'Bearer']),
            Str::is('GET https://openidconnect.googleapis.com/v1/userinfo', $key) => Http::response(['email' => 'calendar@example.test', 'email_verified' => true]),
            Str::is('GET https://www.googleapis.com/calendar/v3/calendars/*', $key) => Http::response(['error' => ['code' => 404]], 404),
            Str::is('POST https://www.googleapis.com/calendar/v3/calendars', $key) => Http::response(['id' => 'new-calendar@group.calendar.google.com', 'summary' => 'Test Location Bookings (testing)']),
            Str::is('POST https://www.googleapis.com/calendar/v3/calendars/*/events', $key) => Http::response(['id' => 'event-1']),
            Str::is('PATCH https://www.googleapis.com/calendar/v3/calendars/*/events/*', $key) => Http::response(['id' => 'event-1']),
            Str::is('DELETE https://www.googleapis.com/calendar/v3/calendars/*/events/*', $key) => Http::response(null, 204),
            default => Http::response(['error' => 'unexpected '.$key], 500),
        };
    });
}

function connected(array $attributes = []): CalendarConnection
{
    return CalendarConnection::factory()->create([
        'status' => 'connected', 'account_email' => 'calendar@example.test', 'refresh_token' => GOOGLE_TOKEN,
        'calendar_id' => 'cal-1', 'calendar_name' => 'Test Location Bookings', 'connected_at' => now(), ...$attributes,
    ]);
}

/** Starts a connection and answers its state. */
function googleState(): string
{
    $url = test()->postJson('/api/v1/admin/integrations/google/connect')->assertOk()->json('data.redirect_url');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return $query['state'];
}

function googleSent(string $method, string $pattern): array
{
    return Http::recorded(fn (Request $request) => $request->method() === $method && Str::is($pattern, strtok($request->url(), '?')))->values()->all();
}

function acceptForGoogle(BookingRequest $request): void
{
    test()->postJson("/api/v1/admin/bookings/{$request->ulid}/accept", ['date' => '2026-12-08', 'time' => '09:30', 'length_min' => 60, 'customer_id' => null, 'note_to_customer' => 'Secret note'])->assertOk();
}

// Connect

it('answers Google\'s sign-in URL with the scopes, offline access, consent, the callback and a state', function () {
    $url = $this->postJson('/api/v1/admin/integrations/google/connect')->assertOk()->json('data.redirect_url');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect($url)->toStartWith('https://accounts.google.com/o/oauth2/v2/auth?')
        ->and($query)->toMatchArray([
            'client_id' => 'test-client-id',
            'redirect_uri' => 'http://localhost/api/v1/admin/integrations/google/callback',
            'response_type' => 'code',
            'scope' => GOOGLE_SCOPES,
            'access_type' => 'offline',
            'prompt' => 'consent',
        ])
        ->and(strlen($query['state']))->toBe(40);
});

it('answers 409 not_configured without an OAuth client', function () {
    config(['bookings.google.client_id' => null]);

    $this->postJson('/api/v1/admin/integrations/google/connect')->assertStatus(409)->assertJsonPath('code', 'not_configured');
});

it('connects: the account, the encrypted token, a new calendar in the location\'s zone, and an audit entry', function () {
    fakeGoogle();
    $state = googleState();

    $this->get("/api/v1/admin/integrations/google/callback?state={$state}&code=test-code")->assertRedirect('/?google=connected');

    $connection = CalendarConnection::query()->sole();
    $raw = DB::table('booking_calendar_connections')->value('refresh_token');
    $created = googleSent('POST', 'https://www.googleapis.com/calendar/v3/calendars');

    expect($connection->status)->toBe('connected')
        ->and($connection->account_email)->toBe('calendar@example.test')
        ->and($connection->refresh_token)->toBe(GOOGLE_TOKEN)
        ->and($raw)->not->toContain(GOOGLE_TOKEN)
        ->and($connection->connected_by)->toBe($this->staff->id)
        ->and($connection->calendar_id)->toBe('new-calendar@group.calendar.google.com')
        ->and($connection->calendar_name)->toBe('Test Location Bookings (testing)')
        ->and($created)->toHaveCount(1)
        ->and($created[0][0]->data())->toBe(['summary' => 'Test Location Bookings (testing)', 'timeZone' => 'Australia/Perth'])
        ->and(googleSent('POST', 'https://oauth2.googleapis.com/token')[0][0]->data())->toMatchArray([
            'code' => 'test-code', 'grant_type' => 'authorization_code', 'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret', 'redirect_uri' => 'http://localhost/api/v1/admin/integrations/google/callback',
        ]);

    $entry = collect($this->audit->entries)->firstWhere('event', 'integration.google_connected');

    expect($entry)->not->toBeNull()
        ->and(json_encode($entry['properties']))->not->toContain('calendar@example.test')
        ->and(implode("\n", $this->logged))->not->toContain(GOOGLE_TOKEN);

    $this->getJson('/api/v1/admin/integrations/google')
        ->assertJsonPath('data.status', 'connected')
        ->assertJsonPath('data.account_email', 'calendar@example.test')
        ->assertDontSee(GOOGLE_TOKEN);
});

it('refuses an unknown, reused or other user\'s state, storing nothing', function () {
    fakeGoogle();

    $this->get('/api/v1/admin/integrations/google/callback?state='.str_repeat('x', 40).'&code=test-code')
        ->assertRedirect('/?google=error&code=invalid_state');

    $state = googleState();
    $this->actingAs(staff('Other Staff'))->get("/api/v1/admin/integrations/google/callback?state={$state}&code=test-code")
        ->assertRedirect('/?google=error&code=invalid_state');
    $this->actingAs($this->staff)->get("/api/v1/admin/integrations/google/callback?state={$state}&code=test-code")
        ->assertRedirect('/?google=error&code=invalid_state');

    expect(CalendarConnection::query()->where('status', 'connected')->count())->toBe(0);
    Http::assertNothingSent();
});

it('refuses a grant without the calendar scope, storing nothing', function () {
    fakeGoogle(['POST https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'test-access-token', 'refresh_token' => GOOGLE_TOKEN, 'scope' => 'openid email'])]);
    $state = googleState();

    $this->get("/api/v1/admin/integrations/google/callback?state={$state}&code=test-code")
        ->assertRedirect('/?google=error&code=missing_scope');

    expect(CalendarConnection::query()->where('status', 'connected')->count())->toBe(0)
        ->and(CalendarConnection::query()->whereNotNull('refresh_token')->count())->toBe(0);
});

it('answers denied when Google sends an error back', function () {
    fakeGoogle();
    $state = googleState();

    $this->get("/api/v1/admin/integrations/google/callback?state={$state}&error=access_denied")
        ->assertRedirect('/?google=error&code=denied');
});

it('reuses the stored calendar when Google still has it', function () {
    connected(['status' => 'disconnected', 'refresh_token' => null, 'calendar_id' => 'cal-kept', 'calendar_name' => 'Kept Bookings']);
    fakeGoogle(['GET https://www.googleapis.com/calendar/v3/calendars/cal-kept' => Http::response(['id' => 'cal-kept', 'summary' => 'Kept Bookings'])]);
    $state = googleState();

    $this->get("/api/v1/admin/integrations/google/callback?state={$state}&code=test-code")->assertRedirect('/?google=connected');

    expect(CalendarConnection::query()->sole()->calendar_id)->toBe('cal-kept')
        ->and(googleSent('POST', 'https://www.googleapis.com/calendar/v3/calendars'))->toBe([]);
});

it('disconnects: forgets the token, keeps the calendar, calls nothing at Google', function () {
    connected();
    fakeGoogle();

    $this->deleteJson('/api/v1/admin/integrations/google')->assertNoContent();

    $connection = CalendarConnection::query()->sole();

    expect($connection->status)->toBe('disconnected')
        ->and($connection->refresh_token)->toBeNull()
        ->and($connection->account_email)->toBeNull()
        ->and($connection->calendar_id)->toBe('cal-1')
        ->and(collect($this->audit->entries)->where('event', 'integration.google_disconnected'))->toHaveCount(1);
    Http::assertNothingSent();

    $this->getJson('/api/v1/admin/integrations/google')->assertJsonPath('data.status', 'not_connected');
});

it('queues every future confirmed booking once connected', function () {
    fakeGoogle();
    BookingRequest::factory()->confirmed('2026-12-08 09:00')->create();
    BookingRequest::factory()->confirmed('2026-12-09 09:00')->create();
    BookingRequest::factory()->confirmed('2026-12-01 09:00')->create();
    $state = googleState();
    Queue::fake();

    $this->get("/api/v1/admin/integrations/google/callback?state={$state}&code=test-code")->assertRedirect('/?google=connected');

    Queue::assertPushed(SyncBookingToGoogle::class, 2);
    expect(Booking::query()->orderBy('starts_at')->pluck('google_sync_status')->all())->toBe(['off', 'pending', 'pending']);
});

it('reads the status for a user who may manage integrations but not view settings', function () {
    Gate::define('settings.view', fn () => false);

    $this->getJson('/api/v1/admin/integrations/google')->assertOk();

    Gate::define('integrations.manage', fn () => false);

    $this->getJson('/api/v1/admin/integrations/google')->assertForbidden();
});

// Sync

it('inserts the booking\'s event on accept, with the fields and without notes, reasons or attendees', function () {
    connected();
    fakeGoogle();
    $request = BookingRequest::factory()->create();

    acceptForGoogle($request);

    $booking = $request->fresh()->booking;
    $inserts = googleSent('POST', 'https://www.googleapis.com/calendar/v3/calendars/cal-1/events');
    $event = $inserts[0][0]->data();

    expect($inserts)->toHaveCount(1)
        ->and($booking->google_event_id)->toBe('event-1')
        ->and($booking->google_sync_status)->toBe('ok')
        ->and($booking->google_synced_at)->not->toBeNull()
        ->and($booking->google_sync_error)->toBeNull()
        ->and($event['summary'])->toBe('Consultation – Test Customer')
        ->and($event['start'])->toBe(['dateTime' => '2026-12-08T09:30:00+08:00', 'timeZone' => 'Australia/Perth'])
        ->and($event['end'])->toBe(['dateTime' => '2026-12-08T10:30:00+08:00', 'timeZone' => 'Australia/Perth'])
        ->and($event['extendedProperties']['private']['booking_id'])->toBe($request->ulid)
        ->and($event['description'])->toContain('Consultation')
        ->toContain('Test Customer')
        ->toContain('customer@example.test')
        ->toContain('+1 555 000 0000')
        ->toContain("http://localhost/admin/bookings/{$request->ulid}")
        ->not->toContain('Secret note')
        ->and($event)->not->toHaveKey('attendees')
        ->and($inserts[0][0]->header('Authorization'))->toBe(['Bearer test-access-token']);
});

it('patches on reschedule, inserts again when Google lost the event, and deletes on cancel', function () {
    connected();
    fakeGoogle();
    $request = BookingRequest::factory()->create();
    acceptForGoogle($request);

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/reschedule", ['date' => '2026-12-09', 'time' => '10:00', 'length_min' => 30])->assertOk();

    expect(googleSent('PATCH', 'https://www.googleapis.com/calendar/v3/calendars/cal-1/events/event-1'))->toHaveCount(1);

    fakeGoogle([
        'PATCH https://www.googleapis.com/calendar/v3/calendars/cal-1/events/event-1' => Http::response(['error' => ['code' => 404]], 404),
        'POST https://www.googleapis.com/calendar/v3/calendars/cal-1/events' => Http::response(['id' => 'event-2']),
    ]);
    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/reschedule", ['date' => '2026-12-10', 'time' => '10:00', 'length_min' => 30])->assertOk();

    expect($request->fresh()->booking->google_event_id)->toBe('event-2')
        ->and($request->fresh()->booking->google_sync_status)->toBe('ok');

    fakeGoogle();
    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/cancel", ['reason' => 'Secret reason'])->assertOk();

    expect(googleSent('DELETE', 'https://www.googleapis.com/calendar/v3/calendars/cal-1/events/event-2'))->toHaveCount(1)
        ->and($request->fresh()->booking->google_event_id)->toBeNull()
        ->and($request->fresh()->booking->google_sync_status)->toBe('ok');
});

it('deletes the event when a confirmed booking is deleted', function () {
    connected();
    fakeGoogle();
    $request = BookingRequest::factory()->create();
    acceptForGoogle($request);

    $this->deleteJson("/api/v1/admin/bookings/{$request->ulid}")->assertNoContent();

    expect(googleSent('DELETE', 'https://www.googleapis.com/calendar/v3/calendars/cal-1/events/event-1'))->toHaveCount(1);
});

it('leaves the booking off when Google isn\'t connected, and calls nothing', function () {
    fakeGoogle();
    $request = BookingRequest::factory()->create();

    acceptForGoogle($request);

    expect($request->fresh()->booking->google_sync_status)->toBe('off');
    Http::assertNothingSent();
});

it('throws for the next try on a queue, marks failed with the code after the last, and retries on request', function () {
    connected();
    fakeGoogle(['POST https://www.googleapis.com/calendar/v3/calendars/cal-1/events' => Http::response(['error' => ['message' => 'Backend Error for calendar@example.test']], 500)]);
    Queue::fake();
    $request = BookingRequest::factory()->create();
    acceptForGoogle($request);
    $job = Queue::pushed(SyncBookingToGoogle::class)->first();
    $job->withFakeQueueInteractions();

    try {
        $job->handle();
        $thrown = null;
    } catch (GoogleSyncFailed $e) {
        $thrown = $e;
    }

    expect($thrown?->getMessage())->toBe('server_error')
        ->and($job->tries)->toBe(3)
        ->and($job->backoff())->toBe([10, 60])
        ->and($request->fresh()->booking->google_sync_status)->toBe('pending');

    $job->failed($thrown);

    expect($request->fresh()->booking->only(['google_sync_status', 'google_sync_error']))->toBe(['google_sync_status' => 'failed', 'google_sync_error' => 'server_error']);

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/calendar-sync")->assertStatus(202);

    expect($request->fresh()->booking->google_sync_status)->toBe('pending')
        ->and(collect($this->audit->entries)->where('event', 'booking.calendar_retried'))->toHaveCount(1);
    Queue::assertPushed(SyncBookingToGoogle::class, 2);

    fakeGoogle();
    Queue::pushed(SyncBookingToGoogle::class)->last()->handle();

    expect($request->fresh()->booking->google_sync_status)->toBe('ok');
    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/calendar-sync")->assertStatus(409)->assertJsonPath('code', 'nothing_to_retry');
    expect(implode("\n", $this->logged))->not->toContain('calendar@example.test')->not->toContain(GOOGLE_TOKEN);
});

it('records a failed sync at once when run without a queue, and the decision stands', function () {
    connected();
    fakeGoogle(['POST https://www.googleapis.com/calendar/v3/calendars/cal-1/events' => Http::response(null, 503)]);
    $request = BookingRequest::factory()->create();

    acceptForGoogle($request);

    expect($request->fresh()->status)->toBe('accepted')
        ->and($request->fresh()->booking->only(['google_sync_status', 'google_sync_error']))->toBe(['google_sync_status' => 'failed', 'google_sync_error' => 'server_error']);
});

it('asks to reconnect after invalid_grant, and fails every pending sync', function () {
    connected();
    $waiting = BookingRequest::factory()->confirmed('2026-12-10 09:00')->create();
    $waiting->booking->update(['google_sync_status' => 'pending']);
    fakeGoogle(['POST https://oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400)]);
    $request = BookingRequest::factory()->create();

    acceptForGoogle($request);

    $connection = CalendarConnection::query()->sole();

    expect($connection->status)->toBe('needs_reconnect')
        ->and($connection->last_error)->toBe('auth_revoked')
        ->and($request->fresh()->booking->only(['google_sync_status', 'google_sync_error']))->toBe(['google_sync_status' => 'failed', 'google_sync_error' => 'auth_revoked'])
        ->and($waiting->fresh()->booking->only(['google_sync_status', 'google_sync_error']))->toBe(['google_sync_status' => 'failed', 'google_sync_error' => 'auth_revoked']);

    $this->getJson('/api/v1/admin/integrations/google')->assertJsonPath('data.status', 'needs_reconnect');
    $this->getJson('/api/v1/admin/bookings/summary')->assertJsonPath('data.calendar.status', 'needs_reconnect');
});
