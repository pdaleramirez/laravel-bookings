<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Schema;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Contracts\OwnerContext;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Models\Customer;
use Pdaleramirez\LaravelBookings\Tests\Fixtures\FixedOwner;
use Pdaleramirez\LaravelBookings\Tests\StringOwnerTestCase;

uses(StringOwnerTestCase::class);

/* Owners with string keys (`bookings.columns.owner_type` = string): '' stands for no owner. */

const OWNER_A = '7d1f6b0e-3c2a-4e8f-9b1d-2a6c5e4f3b21';

const OWNER_B = 'c94e0a52-8f31-4d6b-a7e2-5b9f1c3d8e40';

it('makes the owner column a string, with \'\' for no owner', function () {
    expect(Bookings::noOwner())->toBe('')
        ->and(Schema::getColumnType('booking_requests', 'owner_id'))->toBeIn(['varchar', 'string', 'text']);

    $id = $this->postJson('/api/v1/bookings', requestBody())->assertCreated()->json('data.id');

    expect(BookingRequest::query()->where('ulid', $id)->value('owner_id'))->toBe('');
});

it('stores the current owner\'s key and keeps owners apart', function () {
    $owner = new FixedOwner(OWNER_A);
    app()->instance(OwnerContext::class, $owner);
    $body = requestBody();

    $one = $this->postJson('/api/v1/bookings', $body)->assertCreated()->json('data');

    $owner->current = OWNER_B;
    $two = $this->postJson('/api/v1/bookings', $body)->assertCreated()->json('data');

    expect($two['reference'])->toBe($one['reference'])
        ->and($two['id'])->not->toBe($one['id'])
        ->and(BookingRequest::query()->count())->toBe(1)
        ->and(BookingRequest::query()->value('owner_id'))->toBe(OWNER_B);
});

it('refuses a duplicate reference, idempotency key or customer number for one string owner', function (Closure $first, Closure $second) {
    app()->instance(OwnerContext::class, new FixedOwner(OWNER_A));
    $first();

    expect($second)->toThrow(UniqueConstraintViolationException::class);
})->with([
    'reference' => [fn () => BookingRequest::factory()->create(['reference' => 'BK-2612-0001']), fn () => BookingRequest::factory()->create(['reference' => 'BK-2612-0001'])],
    'idempotency key' => [fn () => BookingRequest::factory()->create(['idempotency_key' => '3f6c1f9e-2b7a-4c1e-9a55-0d6b8f1e2a10']), fn () => BookingRequest::factory()->create(['idempotency_key' => '3f6c1f9e-2b7a-4c1e-9a55-0d6b8f1e2a10'])],
    'customer number' => [fn () => Customer::factory()->create(['customer_no' => 'CUS-000001']), fn () => Customer::factory()->create(['customer_no' => 'CUS-000001'])],
]);

it('refuses a duplicate reference with no owner too', function () {
    BookingRequest::factory()->create(['reference' => 'BK-2612-0001']);

    expect(fn () => BookingRequest::factory()->create(['reference' => 'BK-2612-0001']))->toThrow(UniqueConstraintViolationException::class);
});
