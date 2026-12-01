<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Tests;

/** A host that renames a table, keeps its own migrations and registers the routes itself. */
abstract class ConfiguredTestCase extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('bookings.tables.booking_requests', 'host_requests');
        $app['config']->set('bookings.columns.customer', 'client_id');
        $app['config']->set('bookings.migrations.load', false);
        $app['config']->set('bookings.routes.enabled', false);
    }
}
