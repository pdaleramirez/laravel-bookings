<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Pdaleramirez\LaravelBookings\Tests\Fixtures\User;
use Pdaleramirez\LaravelBookings\Tests\TestCase;

// tests/Unit is plain PHP; tests/Config boots its own app (ConfiguredTestCase).
uses(TestCase::class, RefreshDatabase::class)->in('Feature');

/** A valid public booking request body. */
function requestBody(array $overrides = []): array
{
    return [
        'idempotency_key' => (string) Str::uuid(),
        'service_id' => 'consultation',
        'preferred_date' => null,
        'preferred_time' => '2:00 PM',
        'name' => 'Test Customer',
        'email' => 'customer@example.test',
        'phone' => '+1 555 000 0000',
        'consent' => true,
        ...$overrides,
    ];
}

/** A signed-in staff member. */
function staff(string $name = 'Test Staff'): User
{
    return User::query()->create(['name' => $name, 'email' => Str::slug($name).'@example.test', 'password' => 'not-used']);
}

/** Sets one of the single-site settings (`bookings.defaults`), e.g. the Turnstile secret. */
function bookingSetting(string $key, mixed $value): void
{
    config(['bookings.defaults' => [...config('bookings.defaults'), $key => $value]]);
}
