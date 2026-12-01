<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Support\BookingIntake;
use Pdaleramirez\LaravelBookings\Tests\Fixtures\HostBookingRequest;
use Pdaleramirez\LaravelBookings\Tests\HostOverridesTestCase;

uses(HostOverridesTestCase::class);

/* A host's route prefixes, middleware and name prefixes, and its own model class. */

it('registers the routes under the host\'s prefixes and names', function () {
    expect(Route::getRoutes()->getByName('bk.public.bookings.request')?->uri())->toBe('bookings-api/bookings')
        ->and(Route::getRoutes()->getByName('bk.staff.bookings.list')?->uri())->toBe('bookings-api/staff/bookings')
        ->and(Route::has('api.v1.public.bookings.request'))->toBeFalse();

    $this->postJson('/api/v1/bookings', requestBody())->assertNotFound();
});

it('runs the host\'s middleware on both groups', function () {
    $this->postJson('/bookings-api/bookings', requestBody())->assertCreated()->assertHeader('X-Host-Marker', 'yes');
    $this->actingAs(staff())->getJson('/bookings-api/staff/bookings')->assertOk()->assertHeader('X-Host-Marker', 'yes');
});

it('stores and reads requests through the host\'s model', function () {
    HostBookingRequest::$created = 0;
    $body = requestBody();

    $id = $this->postJson('/bookings-api/bookings', $body)->assertCreated()->json('data.id');

    expect(HostBookingRequest::$created)->toBe(1)
        ->and(BookingIntake::replay($body['idempotency_key']))->toBeInstanceOf(HostBookingRequest::class);

    $this->actingAs(staff())->getJson("/bookings-api/staff/bookings/{$id}")->assertOk()->assertJsonPath('data.id', $id);
    expect(BookingRequest::query()->count())->toBe(1);
});
