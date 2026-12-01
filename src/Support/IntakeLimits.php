<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\RateLimiter;
use Pdaleramirez\LaravelBookings\Bookings;

/**
 * The public request's rate limits, keyed by owner and the visitor's IP hash, never the raw IP:
 * stored requests per IP per hour, attempts per IP per hour (valid or not), and stored requests per
 * owner per 24 hours (`bookings.limits`; the constants are the defaults). Replays and honeypot hits
 * count against nothing.
 */
final class IntakeLimits
{
    public const STORED_PER_IP = 5;

    public const ATTEMPTS_PER_IP = 30;

    public const STORED_PER_OWNER = 200;

    private const HOUR = 3600;

    private const DAY = 86400;

    /**
     * Counts this attempt, then answers the seconds until the visitor may try again when it is over
     * the limit, else null. Counting first keeps a parallel burst from slipping past.
     */
    public static function countAttempt(string $ipHash): ?int
    {
        $key = self::key('attempts', $ipHash);

        return RateLimiter::hit($key, self::HOUR) > self::limit('attempts_per_ip', self::ATTEMPTS_PER_IP) ? max(1, RateLimiter::availableIn($key)) : null;
    }

    /**
     * Reserves one stored request for this visitor and the owner, counting first: answers the seconds
     * to wait when either limit is reached (nothing stays reserved then), else null. Give the
     * reservation back with releaseStored() when nothing is stored after all.
     */
    public static function reserveStored(string $ipHash): ?int
    {
        $ip = self::key('stored-ip', $ipHash);
        $owner = self::key('stored-owner');

        if (RateLimiter::hit($ip, self::HOUR) > self::limit('stored_per_ip', self::STORED_PER_IP)) {
            RateLimiter::decrement($ip, self::HOUR);

            return max(1, RateLimiter::availableIn($ip));
        }

        if (RateLimiter::hit($owner, self::DAY) > self::limit('stored_per_owner', self::STORED_PER_OWNER)) {
            RateLimiter::decrement($owner, self::DAY);
            RateLimiter::decrement($ip, self::HOUR);

            return max(1, RateLimiter::availableIn($owner));
        }

        return null;
    }

    public static function releaseStored(string $ipHash): void
    {
        self::giveBack(self::key('stored-ip', $ipHash), self::HOUR);
        self::giveBack(self::key('stored-owner'), self::DAY);
    }

    /** Gives back the attempt a request counted when it turns out to be a replay, which counts against nothing. */
    public static function releaseAttempt(string $ipHash): void
    {
        self::giveBack(self::key('attempts', $ipHash), self::HOUR);
    }

    /** The 429 a visitor over a limit gets, with Retry-After. */
    public static function refusal(int $seconds): JsonResponse
    {
        return ApiResponse::error(429, Bookings::message('rate_limited'), 'rate_limited', ['retry_after' => $seconds], ['Retry-After' => (string) $seconds]);
    }

    /** HMAC-SHA256 of the IP with the app key: stored and used for limits; the raw IP never is. */
    public static function ipHash(string $ip): string
    {
        return hash_hmac('sha256', $ip, (string) config('app.key'));
    }

    /** Never below zero: a counter whose window ended meanwhile has nothing to give back. */
    private static function giveBack(string $key, int $decaySeconds): void
    {
        if (RateLimiter::attempts($key) > 0) {
            RateLimiter::decrement($key, $decaySeconds);
        }
    }

    private static function limit(string $key, int $default): int
    {
        return (int) config("bookings.limits.{$key}", $default);
    }

    private static function key(string $kind, ?string $ipHash = null): string
    {
        return 'bookings:'.$kind.':'.Bookings::ownerKey().($ipHash === null ? '' : ':'.$ipHash);
    }
}
