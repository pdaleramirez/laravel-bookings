<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Pdaleramirez\LaravelBookings\Support\LocationCalendar;

/* With no location, dates use `bookings.fallback_timezone`, which defaults to the app's zone. */

it('falls back to the app\'s zone by default', function () {
    config(['app.timezone' => 'Europe/Berlin', 'bookings.fallback_timezone' => null]);

    expect(LocationCalendar::fallbackZone())->toBe('Europe/Berlin');
});

it('uses the configured fallback zone when there is no location', function () {
    config(['bookings.location' => null, 'bookings.fallback_timezone' => 'Pacific/Kiritimati']);
    // 30 November 2026, 11:00 UTC is 1 December 01:00 in Kiritimati (UTC+14).
    $this->travelTo(CarbonImmutable::parse('2026-11-30 11:00', 'UTC'));

    expect(LocationCalendar::fallbackZone())->toBe('Pacific/Kiritimati');

    $this->postJson('/api/v1/bookings', requestBody(['company' => 'Acme']))
        ->assertCreated()
        ->assertJsonPath('data.reference', fn (string $reference) => str_starts_with($reference, 'BK-2612-'));

    $this->actingAs(staff())->getJson('/api/v1/admin/bookings/day?date=2026-12-01')
        ->assertOk()
        ->assertJsonPath('timezone', 'Pacific/Kiritimati');
});
