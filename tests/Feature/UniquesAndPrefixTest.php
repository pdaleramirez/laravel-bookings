<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Pdaleramirez\LaravelBookings\Contracts\OwnerContext;
use Pdaleramirez\LaravelBookings\Models\Customer;
use Pdaleramirez\LaravelBookings\Support\BookingReferences;
use Pdaleramirez\LaravelBookings\Support\LocationCalendar;
use Pdaleramirez\LaravelBookings\Tests\Fixtures\FixedOwner;

/* Customer numbers are unique per owner; a reference prefix must fit the reference column. */

it('refuses a duplicate customer number in single-site mode', function () {
    Customer::factory()->create(['customer_no' => 'CUS-000001']);

    expect(fn () => Customer::factory()->create(['customer_no' => 'CUS-000001']))->toThrow(UniqueConstraintViolationException::class);
});

it('allows the same customer number for different owners', function () {
    $owner = new FixedOwner(1);
    app()->instance(OwnerContext::class, $owner);
    Customer::factory()->create(['customer_no' => 'CUS-000001']);

    $owner->current = 2;
    Customer::factory()->create(['customer_no' => 'CUS-000001']);

    expect(Customer::withoutGlobalScopes()->where('customer_no', 'CUS-000001')->count())->toBe(2);
});

it('takes a reference prefix of up to ten characters', function () {
    bookingSetting('booking.reference_prefix', 'ABCDEFGHIJ');

    $reference = $this->postJson('/api/v1/bookings', requestBody())->assertCreated()->json('data.reference');

    expect($reference)->toBe('ABCDEFGHIJ-2612-0001')
        ->and(strlen($reference))->toBe(20);
});

it('refuses a reference prefix that can\'t fit the column', function () {
    bookingSetting('booking.reference_prefix', 'ABCDEFGHIJK');

    expect(fn () => BookingReferences::decoy(LocationCalendar::current()))->toThrow(LogicException::class);
});
