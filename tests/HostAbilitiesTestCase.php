<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;

/** A host with its own permission system: the package defines no abilities. */
abstract class HostAbilitiesTestCase extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('bookings.authorization.define_abilities', false);
        $app['config']->set('bookings.authorization.abilities.view', 'host.see-bookings');
    }
}
