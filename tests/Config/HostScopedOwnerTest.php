<?php

declare(strict_types=1);

use Pdaleramirez\LaravelBookings\Contracts\OwnerContext;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Tests\Fixtures\FixedOwner;
use Pdaleramirez\LaravelBookings\Tests\HostScopedTestCase;

uses(HostScopedTestCase::class);

/* When the host scopes its own models, the package fills the owner only when there is one: no owner is the host's to refuse. */

it('leaves the owner alone when there is none, so the host\'s own guard decides', function () {
    // Only what was set is on the model after the insert; the column's own default isn't read back.
    expect(BookingRequest::factory()->create()->getAttribute('owner_id'))->toBeNull();
});

it('still fills the current owner', function () {
    app()->instance(OwnerContext::class, new FixedOwner(5));

    expect(BookingRequest::factory()->create()->getAttribute('owner_id'))->toBe(5);
});
