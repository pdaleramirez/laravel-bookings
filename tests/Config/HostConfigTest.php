<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Tests\ConfiguredTestCase;

uses(ConfiguredTestCase::class);

/* A host's table and column names, its own migrations, its own routes. */

it('uses the configured table and column names', function () {
    $booking = new BookingRequest;

    expect($booking->getTable())->toBe('host_requests')
        ->and($booking->customer()->getForeignKeyName())->toBe('client_id');
});

it('loads no migrations when the host keeps its own', function () {
    $this->artisan('migrate')->assertSuccessful();

    expect(Schema::hasTable('host_requests'))->toBeFalse()
        ->and(Schema::hasTable('booking_requests'))->toBeFalse();
});

it('registers no routes when they are switched off', function () {
    expect(Route::has('api.v1.public.bookings.request'))->toBeFalse()
        ->and(Route::has('api.v1.admin.bookings.list'))->toBeFalse();

    $this->postJson('/api/v1/bookings', requestBody())->assertNotFound();
});
