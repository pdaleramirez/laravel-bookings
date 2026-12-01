<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Pdaleramirez\LaravelBookings\Contracts\AuditTrail;
use Pdaleramirez\LaravelBookings\Contracts\Locations;
use Pdaleramirez\LaravelBookings\Contracts\OwnerContext;
use Pdaleramirez\LaravelBookings\Contracts\RichText;
use Pdaleramirez\LaravelBookings\Contracts\ServiceCatalog;
use Pdaleramirez\LaravelBookings\Contracts\Settings;
use Pdaleramirez\LaravelBookings\Contracts\UserPresenter;
use Pdaleramirez\LaravelBookings\Tests\Fixtures\FixedOwner;
use Pdaleramirez\LaravelBookings\Values\Location;

/* The provider, contracts, config, migrations, routes and abilities. */

it('binds every contract to a single-site default', function (string $contract) {
    expect(app($contract))->toBeInstanceOf($contract);
})->with([OwnerContext::class, Locations::class, ServiceCatalog::class, Settings::class, AuditTrail::class, RichText::class, UserPresenter::class]);

it('lets a host rebind a contract', function () {
    app()->instance(OwnerContext::class, new FixedOwner(7));

    expect(app(OwnerContext::class)->id())->toBe(7);
});

it('has no owner and the configured location in a single-site app', function () {
    $location = app(Locations::class)->current();

    expect(app(OwnerContext::class)->id())->toBeNull()
        ->and(app(OwnerContext::class)->logContext())->toBe([])
        ->and($location)->toBeInstanceOf(Location::class)
        ->and($location->name)->toBe('Test Location')
        ->and($location->timezone)->toBe('Australia/Perth');
});

it('merges its config, so a host sets only what it changes', function () {
    expect(config('bookings.tables.booking_requests'))->toBe('booking_requests')
        ->and(config('bookings.columns.owner'))->toBe('owner_id')
        ->and(config('bookings.limits.stored_per_ip'))->toBe(5)
        ->and(config('bookings.limits.attempts_per_ip'))->toBe(30)
        ->and(config('bookings.limits.stored_per_owner'))->toBe(200);
});

it('creates its eight tables', function (string $table) {
    expect(Schema::hasTable($table))->toBeTrue()
        ->and(Schema::hasColumn($table, 'owner_id'))->toBeTrue();
})->with(['booking_requests', 'booking_customers', 'bookings', 'booking_types', 'booking_events', 'booking_messages', 'booking_email_templates', 'booking_calendar_connections']);

it('registers the routes under the configured prefixes and names', function (string $name, string $uri) {
    expect(Route::has($name))->toBeTrue()
        ->and(Route::getRoutes()->getByName($name)->uri())->toBe($uri);
})->with([
    ['api.v1.public.bookings.request', 'api/v1/bookings'],
    ['api.v1.admin.bookings.list', 'api/v1/admin/bookings'],
    ['api.v1.admin.bookings.detail', 'api/v1/admin/bookings/{booking}'],
    ['api.v1.admin.bookings.accept', 'api/v1/admin/bookings/{booking}/accept'],
    ['api.v1.admin.bookings.resend-email', 'api/v1/admin/bookings/{booking}/events/{event}/resend-email'],
    ['api.v1.admin.email-templates.list', 'api/v1/admin/email-templates'],
    ['api.v1.admin.integrations.google.status', 'api/v1/admin/integrations/google'],
]);

it('answers a guest 401 on the admin routes', function () {
    $this->getJson('/api/v1/admin/bookings')->assertUnauthorized();
});

it('gives any signed-in user the abilities when the host asks for the defaults', function () {
    $this->actingAs(staff())->getJson('/api/v1/admin/bookings')->assertOk();
});

it('takes its messages from translations a host can override', function () {
    app('translator')->addLines(['messages.payload_too_large' => 'Too big for us.'], 'en', 'bookings');

    $this->postJson('/api/v1/bookings', requestBody(['name' => str_repeat('a', 9000)]))
        ->assertStatus(413)
        ->assertJsonPath('message', 'Too big for us.');
});
