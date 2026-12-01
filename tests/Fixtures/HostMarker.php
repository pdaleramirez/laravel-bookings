<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Tests\Fixtures;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A host's own middleware: marks every answer it passed through. */
final class HostMarker
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Host-Marker', 'yes');

        return $response;
    }
}
