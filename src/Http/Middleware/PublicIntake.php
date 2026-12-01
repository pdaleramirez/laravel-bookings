<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Support\ApiResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public request's envelope: JSON only (415), at most 8 KB (413), and every answer
 * `Cache-Control: no-store`, since it is about one visitor.
 */
final class PublicIntake
{
    public const MAX_BYTES = 8192;

    public function handle(Request $request, Closure $next): Response
    {
        $response = match (true) {
            strlen((string) $request->getContent()) > self::MAX_BYTES => ApiResponse::error(413, Bookings::message('payload_too_large'), 'payload_too_large'),
            ! $request->isJson() => ApiResponse::error(415, Bookings::message('unsupported_media_type'), 'unsupported_media_type'),
            default => $next($request),
        };

        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
