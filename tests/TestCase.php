<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Tests;

use Carbon\CarbonImmutable;
use Orchestra\Testbench\Concerns\WithLaravelMigrations;
use Orchestra\Testbench\TestCase as Orchestra;
use Pdaleramirez\LaravelBookings\BookingsServiceProvider;
use Pdaleramirez\LaravelBookings\Tests\Fixtures\User;

/**
 * A single-site app: SQLite in memory, one location in Perth, one configured service, and the
 * abilities defined for any signed-in user. Monday 7 December 2026, 10:00 local time.
 */
abstract class TestCase extends Orchestra
{
    use WithLaravelMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00', 'Australia/Perth'));
    }

    protected function getPackageProviders($app): array
    {
        return [BookingsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('bookings.location', [
            'name' => 'Test Location',
            'timezone' => 'Australia/Perth',
            'address' => '1 Example Street',
            'phone' => '+1 555 0100',
            'email' => 'desk@example.test',
            'hours' => [],
        ]);
        $app['config']->set('bookings.services', [
            ['id' => 'cleaning', 'name' => 'Cleaning', 'duration_minutes' => 45],
        ]);
        $app['config']->set('bookings.authorization.define_abilities', true);
    }
}
