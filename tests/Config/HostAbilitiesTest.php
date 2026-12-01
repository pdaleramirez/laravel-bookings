<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Pdaleramirez\LaravelBookings\Tests\HostAbilitiesTestCase;

uses(HostAbilitiesTestCase::class);

/* With the abilities left to the host, the package grants nothing and checks the host's names. */

it('grants nothing on its own', function () {
    $this->actingAs(staff())->getJson('/api/v1/admin/bookings')->assertForbidden();
});

it('checks the ability names the host configured', function () {
    Gate::define('host.see-bookings', fn () => true);

    $this->actingAs(staff())->getJson('/api/v1/admin/bookings')->assertOk();
});
