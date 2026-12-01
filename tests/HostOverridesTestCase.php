<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Pdaleramirez\LaravelBookings\Tests\Fixtures\HostBookingRequest;
use Pdaleramirez\LaravelBookings\Tests\Fixtures\HostMarker;

/** A host with its own route prefixes, middleware and names, and its own request model. */
abstract class HostOverridesTestCase extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('bookings.routes.public', ['prefix' => 'bookings-api', 'middleware' => ['api', HostMarker::class], 'without_middleware' => [], 'name' => 'bk.public.']);
        $app['config']->set('bookings.routes.admin', ['prefix' => 'bookings-api/staff', 'middleware' => ['api', 'auth', HostMarker::class], 'without_middleware' => [], 'name' => 'bk.staff.']);
        $app['config']->set('bookings.models.booking_request', HostBookingRequest::class);
    }
}
