<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Knuckles\Scribe\Attributes\Authenticated;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Calendar\Google\GoogleCalendar;
use Pdaleramirez\LaravelBookings\Calendar\Google\GoogleClient;
use Pdaleramirez\LaravelBookings\Calendar\Google\GoogleSyncFailed;
use Pdaleramirez\LaravelBookings\Contracts\AuditTrail;
use Pdaleramirez\LaravelBookings\Contracts\CalendarNames;
use Pdaleramirez\LaravelBookings\Contracts\UserPresenter;
use Pdaleramirez\LaravelBookings\Models\Booking;
use Pdaleramirez\LaravelBookings\Models\CalendarConnection;
use Pdaleramirez\LaravelBookings\Support\ApiResponse;
use Pdaleramirez\LaravelBookings\Support\LocationCalendar;

/**
 * The owner's Google Calendar connection: status, connect (Google's sign-in), the callback, and disconnect.
 */
#[Group('Bookings: Google Calendar', 'One calendar per owner, in its own Google account.')]
final class GoogleCalendarController extends Controller
{
    #[Endpoint('Google Calendar status', '`not_connected`, `connected` or `needs_reconnect`. `settings.view` or `integrations.manage`.')]
    #[Authenticated]
    #[Response(status: 200, content: '{"data": {"status": "connected", "account_email": "location@example.test", "calendar_name": "Bookings", "connected_at": "2026-12-01T03:00:00Z", "connected_by": {"id": "01jdz8m4q7b2c3d4e5f6g7h8j9", "name": "Test Owner"}}}')]
    #[Response(status: 401, content: Examples::UNAUTHENTICATED)]
    #[Response(status: 403, content: Examples::FORBIDDEN)]
    public function status(): JsonResponse
    {
        abort_unless(Gate::any([Bookings::ability('settings_view'), Bookings::ability('integrations')]), 403);

        $connection = Bookings::model('calendar_connection')::query()->with('connectedBy')->where('provider', CalendarConnection::GOOGLE)->first();
        $connected = $connection !== null && $connection->status !== 'disconnected';

        return new JsonResponse(['data' => [
            'status' => $connected ? $connection->status : 'not_connected',
            'account_email' => $connected ? $connection->account_email : null,
            'calendar_name' => $connected ? $connection->calendar_name : null,
            'connected_at' => $connected ? $connection->connected_at?->toIso8601ZuluString() : null,
            'connected_by' => $connected ? app(UserPresenter::class)->present($connection->connectedBy) : null,
        ]]);
    }

    #[Endpoint('Connect Google Calendar', 'Answers the Google sign-in URL to open (scopes `calendar.app.created`, `openid`, `email`). `integrations.manage`.')]
    #[Authenticated]
    #[Response(status: 200, content: '{"data": {"redirect_url": "https://accounts.google.com/o/oauth2/v2/auth?client_id=…&scope=…&state=…"}}')]
    #[Response(status: 409, description: 'No OAuth client is configured.', content: '{"message": "Google Calendar isn\'t set up on this server.", "code": "not_configured"}')]
    #[Response(status: 401, content: Examples::UNAUTHENTICATED)]
    #[Response(status: 403, content: Examples::FORBIDDEN)]
    public function connect(): JsonResponse
    {
        if (! $this->client->configured()) {
            return ApiResponse::error(409, Bookings::message('google_not_configured'), 'not_configured');
        }

        $state = Str::random(40);
        Cache::put(self::stateKey($state), ['owner' => Bookings::ownerKey(), 'user' => auth()->id()], now()->addMinutes(10));

        return new JsonResponse(['data' => ['redirect_url' => $this->client->authUrl($state, self::callbackUrl())]]);
    }

    #[Endpoint('Google sign-in callback', 'Where Google sends the browser back, on the host the connection started from. Signed in by the session cookie (Google\'s redirect carries no Referer from the app). Always redirects to `bookings.google.return_url`, with `?google=connected` or `?google=error&code=…` (`signed_out`, `forbidden`, `invalid_state`, `denied`, `missing_scope`, `exchange_failed`). `integrations.manage`.')]
    #[Authenticated]
    #[Response(status: 302, description: 'Back to the admin, connected or with an error code.')]
    public function callback(Request $request): RedirectResponse
    {
        // Checked here, not by middleware: a browser coming back from Google gets a redirect, never a 401 or 403.
        $user = $request->user();

        if ($user === null) {
            return $this->back('error', 'signed_out');
        }

        if (Gate::forUser($user)->denies(Bookings::ability('integrations'))) {
            return $this->back('error', 'forbidden');
        }

        // Single use: the state is claimed (read and removed) under a lock.
        $state = (string) $request->query('state', '');
        $started = $state === '' ? null : self::claim(self::stateKey($state));

        if (! is_array($started) || ! hash_equals((string) $started['owner'], (string) Bookings::ownerKey()) || ! hash_equals((string) $started['user'], (string) auth()->id())) {
            return $this->back('error', 'invalid_state');
        }

        if ($request->filled('error') || ! $request->filled('code')) {
            return $this->back('error', 'denied');
        }

        try {
            $grant = $this->client->exchange((string) $request->query('code'), self::callbackUrl());

            if (! in_array(GoogleClient::CALENDAR_SCOPE, $grant['scopes'], true)) {
                return $this->back('error', 'missing_scope');
            }

            if (blank($grant['refresh_token']) || blank($grant['access_token'])) {
                return $this->back('error', 'exchange_failed');
            }

            $email = $this->client->email($grant['access_token']);
            $connection = Bookings::model('calendar_connection')::query()->firstOrNew(['provider' => CalendarConnection::GOOGLE]);
            [$calendarId, $calendarName] = $this->calendar($connection, $grant['access_token']);
        } catch (GoogleSyncFailed) {
            return $this->back('error', 'exchange_failed');
        }

        $connection->getConnection()->transaction(function () use ($connection, $grant, $email, $calendarId, $calendarName): void {
            $connection->forceFill([
                'account_email' => $email,
                'refresh_token' => $grant['refresh_token'],
                'calendar_id' => $calendarId,
                'calendar_name' => $calendarName,
                'status' => 'connected',
                'connected_by' => auth()->id(),
                'connected_at' => now(),
                'last_error' => null,
            ])->save();

            app(AuditTrail::class)->record('integration.google_connected', $connection, ['provider' => CalendarConnection::GOOGLE]);

            // Every booking still to come goes to the calendar.
            $calendar = app(GoogleCalendar::class);
            Bookings::model('booking')::query()->where('status', Booking::CONFIRMED)->where('starts_at', '>', now())
                ->whereHas('bookingRequest')->get()->each(fn (Booking $booking) => $calendar->queue($booking));

            // Events a revoked grant kept from being deleted (cancelled or deleted bookings) are removed now.
            Bookings::model('booking')::query()->withTrashed()->whereNotNull('google_event_id')->where('google_sync_status', 'failed')
                ->where(fn ($query) => $query->where('status', Booking::CANCELLED)->orWhereNotNull('deleted_at'))
                ->get()->each(fn (Booking $booking) => $calendar->queue($booking, force: true));
        });

        return $this->back('connected');
    }

    #[Endpoint('Disconnect Google Calendar', 'Forgets the token and keeps the calendar, so reconnecting the same account reuses it. Doesn\'t revoke at Google. `integrations.manage`.')]
    #[Authenticated]
    #[Response(status: 204)]
    #[Response(status: 401, content: Examples::UNAUTHENTICATED)]
    #[Response(status: 403, content: Examples::FORBIDDEN)]
    public function disconnect(): HttpResponse
    {
        $connection = Bookings::model('calendar_connection')::query()->where('provider', CalendarConnection::GOOGLE)->first();

        if ($connection !== null) {
            // The calendar id stays, so the same account reconnects to the same calendar. Nothing is revoked at
            // Google: another site using the same OAuth client keeps its own connection.
            $connection->forceFill(['refresh_token' => null, 'account_email' => null, 'status' => 'disconnected', 'last_error' => null])->save();
            app(AuditTrail::class)->record('integration.google_disconnected', $connection, ['provider' => CalendarConnection::GOOGLE]);
        }

        return response()->noContent();
    }

    public function __construct(private readonly GoogleClient $client) {}

    /** @return array{0: string, 1: string} the stored calendar if this account still has it, else a new one */
    private function calendar(CalendarConnection $connection, string $accessToken): array
    {
        if (filled($connection->calendar_id) && $this->client->calendarExists($accessToken, (string) $connection->calendar_id)) {
            return [(string) $connection->calendar_id, (string) $connection->calendar_name];
        }

        $location = LocationCalendar::current();
        $name = str_replace(':name', app(CalendarNames::class)->for($location?->location), (string) config('bookings.google.calendar_name', ':name Bookings'))
            .(app()->environment('production') ? '' : ' ('.app()->environment().')');

        return [$this->client->createCalendar($accessToken, $name, $location?->zone() ?? LocationCalendar::fallbackZone()), $name];
    }

    private function back(string $result, ?string $code = null): RedirectResponse
    {
        $url = (string) config('bookings.google.return_url', '/');

        return redirect()->to($url.(str_contains($url, '?') ? '&' : '?').http_build_query(['google' => $result, 'code' => $code]));
    }

    /**
     * Reads and removes a state atomically. A lock decides between two callbacks at once (some cache stores'
     * forget() reports success whether or not it removed anything): the loser, or anyone after, finds nothing.
     */
    private static function claim(string $key): mixed
    {
        $lock = Cache::lock($key.'.claim', 10);

        if (! $lock->get()) {
            return null;
        }

        try {
            $started = Cache::get($key);
            Cache::forget($key);

            return $started;
        } finally {
            $lock->release();
        }
    }

    private static function stateKey(string $state): string
    {
        return 'bookings.google.state.'.hash('sha256', $state);
    }

    private static function callbackUrl(): string
    {
        return route((((array) config('bookings.routes.admin'))['name'] ?? 'api.v1.admin.').'integrations.google.callback');
    }
}
