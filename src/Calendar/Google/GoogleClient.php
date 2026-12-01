<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Calendar\Google;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The few Google calls the calendar needs, over Laravel's HTTP client: OAuth (sign-in URL, code exchange,
 * token refresh, the account's email) and Calendar (get and create a calendar; insert, patch and delete an
 * event). The client ID and secret come from `bookings.google.client_id` / `client_secret` (env only).
 */
final class GoogleClient
{
    public const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public const USERINFO_URL = 'https://openidconnect.googleapis.com/v1/userinfo';

    public const API = 'https://www.googleapis.com/calendar/v3';

    /** Non-sensitive scopes: calendars this app creates, and who signed in. */
    public const CALENDAR_SCOPE = 'https://www.googleapis.com/auth/calendar.app.created';

    public const SCOPES = [self::CALENDAR_SCOPE, 'openid', 'email'];

    public function configured(): bool
    {
        return filled(config('bookings.google.client_id')) && filled(config('bookings.google.client_secret'));
    }

    public function authUrl(string $state, string $redirectUri): string
    {
        return self::AUTH_URL.'?'.http_build_query([
            'client_id' => (string) config('bookings.google.client_id'),
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => implode(' ', self::SCOPES),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{access_token: string, refresh_token: ?string, scopes: list<string>} */
    public function exchange(#[\SensitiveParameter] string $code, string $redirectUri): array
    {
        $data = $this->json(fn () => $this->http()->asForm()->post(self::TOKEN_URL, [
            'code' => $code,
            'client_id' => (string) config('bookings.google.client_id'),
            'client_secret' => (string) config('bookings.google.client_secret'),
            'redirect_uri' => $redirectUri,
            'grant_type' => 'authorization_code',
        ]));

        return [
            'access_token' => (string) ($data['access_token'] ?? ''),
            'refresh_token' => isset($data['refresh_token']) ? (string) $data['refresh_token'] : null,
            'scopes' => array_values(array_filter(explode(' ', (string) ($data['scope'] ?? '')))),
        ];
    }

    /** A fresh access token; `invalid_grant` (revoked or expired) throws auth_revoked. */
    public function accessToken(#[\SensitiveParameter] string $refreshToken): string
    {
        $response = $this->send(fn () => $this->http()->asForm()->post(self::TOKEN_URL, [
            'refresh_token' => $refreshToken,
            'client_id' => (string) config('bookings.google.client_id'),
            'client_secret' => (string) config('bookings.google.client_secret'),
            'grant_type' => 'refresh_token',
        ]));

        if ($response->status() === 400 && $response->json('error') === 'invalid_grant') {
            throw new GoogleSyncFailed(GoogleSyncFailed::AUTH_REVOKED);
        }

        return (string) ($this->json($response)['access_token'] ?? '');
    }

    public function email(#[\SensitiveParameter] string $accessToken): string
    {
        return (string) ($this->json(fn () => $this->http()->withToken($accessToken)->get(self::USERINFO_URL))['email'] ?? '');
    }

    /** Whether the account still has the calendar (another account, or a deleted one, has not). */
    public function calendarExists(#[\SensitiveParameter] string $accessToken, string $calendarId): bool
    {
        $response = $this->send(fn () => $this->http()->withToken($accessToken)->get(self::API.'/calendars/'.rawurlencode($calendarId)));

        if (in_array($response->status(), [403, 404, 410], true)) {
            return false;
        }

        $this->json($response);

        return true;
    }

    public function createCalendar(#[\SensitiveParameter] string $accessToken, string $name, string $timeZone): string
    {
        return (string) $this->json(fn () => $this->http()->withToken($accessToken)->post(self::API.'/calendars', ['summary' => $name, 'timeZone' => $timeZone]))['id'];
    }

    /**
     * @param  array<string, mixed>  $event  with the caller's own `id`, so a retry can't add a second event
     *
     * @throws GoogleSyncFailed conflict when an event with that id already exists
     */
    public function insertEvent(#[\SensitiveParameter] string $accessToken, string $calendarId, array $event): string
    {
        return (string) $this->json(fn () => $this->http()->withToken($accessToken)->post($this->events($calendarId), $event))['id'];
    }

    /**
     * @param  array<string, mixed>  $event
     *
     * @throws GoogleSyncFailed not_found when the event is gone (404 or 410)
     */
    public function patchEvent(#[\SensitiveParameter] string $accessToken, string $calendarId, string $eventId, array $event): string
    {
        return (string) $this->json(fn () => $this->http()->withToken($accessToken)->patch($this->events($calendarId).'/'.rawurlencode($eventId), $event))['id'];
    }

    /** Deletes an event; one that is already gone (404 or 410) counts as deleted. */
    public function deleteEvent(#[\SensitiveParameter] string $accessToken, string $calendarId, string $eventId): void
    {
        $response = $this->send(fn () => $this->http()->withToken($accessToken)->delete($this->events($calendarId).'/'.rawurlencode($eventId)));

        if (! in_array($response->status(), [404, 410], true)) {
            $this->json($response);
        }
    }

    private function events(string $calendarId): string
    {
        return self::API.'/calendars/'.rawurlencode($calendarId).'/events';
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->timeout(15)->connectTimeout(5);
    }

    /** @param callable(): Response $call */
    private function send(callable $call): Response
    {
        try {
            return $call();
        } catch (ConnectionException) {
            throw new GoogleSyncFailed(GoogleSyncFailed::NETWORK);
        }
    }

    /**
     * The JSON body of a successful response; a failure throws its code only.
     *
     * @return array<string, mixed>
     */
    private function json(Response|callable $response): array
    {
        $response = $response instanceof Response ? $response : $this->send($response);

        if ($response->successful()) {
            return (array) $response->json();
        }

        throw new GoogleSyncFailed(match (true) {
            in_array($response->status(), [404, 410], true) => GoogleSyncFailed::NOT_FOUND,
            $response->status() === 409 => GoogleSyncFailed::CONFLICT,
            $response->status() === 401 => GoogleSyncFailed::AUTH_REVOKED,
            $response->status() === 429, $response->status() === 403 && str_contains((string) $response->json('error.errors.0.reason'), 'ateLimit') => GoogleSyncFailed::RATE_LIMITED,
            default => GoogleSyncFailed::SERVER_ERROR,
        });
    }
}
