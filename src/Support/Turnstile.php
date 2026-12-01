<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Contracts\Settings;

/**
 * Cloudflare Turnstile for the public request. A request Cloudflare can't vouch for is refused; when
 * Cloudflare can't be reached it is accepted and flagged, since a real customer's request matters more
 * than one bot getting through (the rate limits still apply).
 */
final class Turnstile
{
    public const ACTION = 'booking';

    public const OFF = 'off';

    public const PASSED = 'passed';

    public const UNVERIFIED = 'unverified';

    public const FAILED = 'failed';

    /** @return self::OFF|self::PASSED|self::UNVERIFIED|self::FAILED */
    public static function check(?string $token, string $ip, string $host): string
    {
        $secret = app(Settings::class)->get('integrations.turnstile_secret_key');

        if (blank($secret)) {
            return self::OFF;
        }

        if (blank($token)) {
            return self::FAILED;
        }

        $timeout = (int) config('bookings.turnstile.timeout', 3);

        try {
            $response = Http::asForm()->timeout($timeout)->connectTimeout($timeout)->post((string) config('bookings.turnstile.siteverify_url'), [
                'secret' => $secret,
                'response' => $token,
                'remoteip' => $ip,
            ]);
        } catch (ConnectionException $e) {
            Log::warning('Turnstile unreachable', Bookings::logContext(['exception' => $e::class]));

            return self::UNVERIFIED;
        }

        if ($response->serverError()) {
            Log::warning('Turnstile server error', Bookings::logContext(['status' => $response->status()]));

            return self::UNVERIFIED;
        }

        $ok = $response->json('success') === true
            && strcasecmp((string) $response->json('hostname'), $host) === 0
            && $response->json('action') === self::ACTION;

        return $ok ? self::PASSED : self::FAILED;
    }
}
