<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Contracts\OwnerContext;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Tests\Fixtures\FixedOwner;
use Pdaleramirez\LaravelBookings\Tests\StringOwnerTestCase;

uses(StringOwnerTestCase::class);

/*
 * With string owner keys, an owner context that answers an integer is still stored and compared as a
 * string: a database would otherwise compare the text column as a number ('' = 0, '123e…' = 123).
 */

it('turns an integer owner key into a string', function (int $key, string $stored) {
    app()->instance(OwnerContext::class, new FixedOwner($key));

    expect(Bookings::ownerKey())->toBe($stored);

    $id = $this->postJson('/api/v1/bookings', requestBody())->assertCreated()->json('data.id');

    expect(DB::table('booking_requests')->where('ulid', $id)->value('owner_id'))->toBe($stored);
})->with([[123, '123'], [0, '0']]);

it('keeps an integer owner apart from a key that starts with its digits and from no owner', function () {
    BookingRequest::factory()->create(['owner_id' => '123e4567-e89b-42d3-a456-426614174000']);
    BookingRequest::factory()->create(['owner_id' => '']);

    app()->instance(OwnerContext::class, new FixedOwner(123));
    expect(BookingRequest::query()->count())->toBe(0);

    app()->instance(OwnerContext::class, new FixedOwner(0));
    expect(BookingRequest::query()->count())->toBe(0);
});
