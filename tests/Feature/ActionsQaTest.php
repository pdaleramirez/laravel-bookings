<?php

declare(strict_types=1);

use Pdaleramirez\LaravelBookings\Contracts\AuditTrail;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Models\Customer;
use Pdaleramirez\LaravelBookings\Tests\Fixtures\RecordingAuditTrail;

/* The QA of staff decisions: what the export records, phone search, customer numbers and daylight saving. */

beforeEach(function () {
    $this->actingAs(staff());
    app()->instance(AuditTrail::class, $this->audit = new RecordingAuditTrail);
});

function qaListed(string $query): array
{
    return array_column(test()->getJson("/api/v1/admin/bookings?{$query}")->assertOk()->json('data'), 'id');
}

it('records whether the export was searched, never the search itself', function (string $query, array $filters, bool $searched) {
    BookingRequest::factory()->create(['name' => 'Searchable Person']);

    test()->get("/api/v1/admin/bookings/export?{$query}")->assertOk()->streamedContent();

    $entry = collect($this->audit->entries)->firstWhere('event', 'booking.exported');

    expect($entry['properties']['filters'])->toBe($filters)
        ->and($entry['properties']['search'])->toBe($searched)
        ->and(json_encode($entry['properties']))->not->toContain('Searchable');
})->with([
    'searched' => ['status=all&search=Searchable', ['status' => 'all'], true],
    'not searched' => ['status=all', ['status' => 'all'], false],
]);

it('finds an international number by its national form', function () {
    config(['bookings.customers.phone_country_code' => '63']);
    $match = BookingRequest::factory()->create(['phone' => '+63 917 123 4567']);
    BookingRequest::factory()->create(['phone' => '+1 555 000 0000']);

    expect(qaListed('search=0917'))->toBe([$match->ulid])
        ->and(qaListed('search=0917%20123%204567'))->toBe([$match->ulid])
        ->and(qaListed('search=%2B63%20917'))->toBe([$match->ulid]);
});

it('numbers customers past 999999 by value, not as text', function () {
    Customer::factory()->create(['customer_no' => 'CUS-999999']);
    Customer::factory()->create(['customer_no' => 'CUS-1000000']);
    $request = BookingRequest::factory()->create(['email' => 'next@example.test']);

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/accept", ['date' => '2026-12-08', 'time' => '09:30', 'length_min' => 60, 'customer_id' => null])
        ->assertOk()
        ->assertJsonPath('data.customer.customer_no', 'CUS-1000001');
});

it('ends a location-local day at the next local midnight, across a daylight-saving change', function () {
    // 1 November 2026 in New York lasts 25 hours: 04:00 UTC to 05:00 UTC the next day.
    config(['bookings.location.timezone' => 'America/New_York']);
    $late = BookingRequest::factory()->confirmed('2026-11-01 23:30', 30)->create(['created_at' => '2026-11-02 04:30:00']);
    BookingRequest::factory()->confirmed('2026-11-02 00:30', 30)->create(['created_at' => '2026-11-02 05:30:00']);

    expect(qaListed('status=confirmed&slot_from=2026-11-01&slot_to=2026-11-01'))->toBe([$late->ulid])
        ->and(qaListed('status=all&requested_from=2026-11-01&requested_to=2026-11-01'))->toBe([$late->ulid]);

    $this->getJson('/api/v1/admin/bookings/day?date=2026-11-01')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $late->ulid);
});
