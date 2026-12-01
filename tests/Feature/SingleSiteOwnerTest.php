<?php

declare(strict_types=1);

use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Models\Customer;

/* A single-site app (no owner, the package's own scoping) fills the sentinel itself. */

it('fills the no-owner sentinel on the model', function () {
    expect(BookingRequest::factory()->create()->getAttribute('owner_id'))->toBe(0)
        ->and(Customer::factory()->create()->getAttribute('owner_id'))->toBe(0);
});
