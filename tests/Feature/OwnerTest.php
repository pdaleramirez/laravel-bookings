<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Pdaleramirez\LaravelBookings\Contracts\OwnerContext;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Tests\Fixtures\FixedOwner;

/* The owner contract: real uniques in single-site mode, owners kept apart. */

it('stores the single-site owner as 0', function () {
    $id = $this->postJson('/api/v1/bookings', requestBody())->assertCreated()->json('data.id');

    expect(BookingRequest::query()->where('ulid', $id)->value('owner_id'))->toBe(0);
});

it('refuses a second request with the same reference in single-site mode', function () {
    BookingRequest::factory()->create(['reference' => 'BK-2612-0001']);

    expect(fn () => BookingRequest::factory()->create(['reference' => 'BK-2612-0001']))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('refuses a second request with the same idempotency key in single-site mode', function () {
    BookingRequest::factory()->create(['idempotency_key' => '3f6c1f9e-2b7a-4c1e-9a55-0d6b8f1e2a10']);

    expect(fn () => BookingRequest::factory()->create(['idempotency_key' => '3f6c1f9e-2b7a-4c1e-9a55-0d6b8f1e2a10']))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('answers a repeated idempotency key with the first request in single-site mode', function () {
    $body = requestBody();

    $first = $this->postJson('/api/v1/bookings', $body)->assertCreated()->json('data');
    $again = $this->postJson('/api/v1/bookings', $body)->assertCreated()->json('data');

    expect($again)->toBe($first)
        ->and(BookingRequest::query()->count())->toBe(1);
});

it('keeps owners apart: rows, numbers, keys and the admin API', function () {
    $owner = new FixedOwner(1);
    app()->instance(OwnerContext::class, $owner);
    $body = requestBody();

    $one = $this->postJson('/api/v1/bookings', $body)->assertCreated()->json('data');

    $owner->current = 2;
    $two = $this->postJson('/api/v1/bookings', $body)->assertCreated()->json('data');

    expect($two['id'])->not->toBe($one['id'])
        ->and($two['reference'])->toBe($one['reference'])
        ->and(BookingRequest::query()->count())->toBe(1)
        ->and(BookingRequest::query()->value('owner_id'))->toBe(2);

    $this->actingAs(staff())->getJson("/api/v1/admin/bookings/{$one['id']}")->assertNotFound();
    $this->getJson('/api/v1/admin/bookings?status=all')->assertOk()->assertJsonCount(1, 'data');
});

it('adds the owner\'s log context to its log lines', function () {
    app()->instance(OwnerContext::class, new FixedOwner(7));
    Log::spy();

    $this->postJson('/api/v1/bookings', requestBody(['company' => 'Acme']))->assertCreated();

    Log::shouldHaveReceived('notice')->once()->withArgs(fn (string $message, array $context = []) => $message === 'bookings.honeypot'
        && $context === ['tenant' => 7]);
});
