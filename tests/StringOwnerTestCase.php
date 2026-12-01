<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;

/** A host whose owners (tenants) have string keys, such as UUIDs. */
abstract class StringOwnerTestCase extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('bookings.columns.owner_type', 'string');
    }
}
