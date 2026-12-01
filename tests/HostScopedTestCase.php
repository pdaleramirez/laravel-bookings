<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;

/** A host whose models scope themselves by owner (`scope_by_owner` off). */
abstract class HostScopedTestCase extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('bookings.scope_by_owner', false);
    }
}
