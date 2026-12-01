<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Mail;
use Pdaleramirez\LaravelBookings\Contracts\AuditTrail;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Tests\Fixtures\RecordingAuditTrail;

/* The list's filters, order and counts, the booking page's same-day bookings, delete, and the CSV export. */

beforeEach(function () {
    $this->actingAs($this->staff = staff());
    app()->instance(AuditTrail::class, $this->audit = new RecordingAuditTrail);
});

function listedIds(string $query): array
{
    return array_column(test()->getJson("/api/v1/admin/bookings?{$query}")->assertOk()->json('data'), 'id');
}

function csvLines(string $query = 'status=all'): array
{
    return array_values(array_filter(explode("\n", test()->get("/api/v1/admin/bookings/export?{$query}")->assertOk()->streamedContent())));
}

it('lists confirmed bookings soonest first and hides past ones, unless a slot filter is set', function () {
    $later = BookingRequest::factory()->confirmed('2026-12-10 09:00')->create();
    $sooner = BookingRequest::factory()->confirmed('2026-12-08 09:00')->create();
    $past = BookingRequest::factory()->confirmed('2026-12-01 09:00')->create();

    expect(listedIds('status=confirmed'))->toBe([$sooner->ulid, $later->ulid])
        ->and(listedIds('status=confirmed&slot_from=2026-11-30'))->toBe([$past->ulid, $sooner->ulid, $later->ulid]);

    $this->getJson('/api/v1/admin/bookings?status=confirmed')->assertJsonPath('meta.counts.confirmed', 3);
});

it('lists declined, cancelled and all newest first', function (string $status) {
    $older = BookingRequest::factory()->{$status === 'all' ? 'declined' : $status}()->create(['created_at' => now()->subDays(2)]);
    $newer = BookingRequest::factory()->{$status === 'all' ? 'cancelled' : $status}()->create(['created_at' => now()->subDay()]);

    expect(listedIds("status={$status}"))->toBe([$newer->ulid, $older->ulid]);
})->with(['declined', 'cancelled', 'all']);

it('finds a phone by its digits', function () {
    $match = BookingRequest::factory()->create(['phone' => '0917 123-4567']);
    BookingRequest::factory()->create(['phone' => '+1 555 000 0000']);

    expect(listedIds('search=0917'))->toBe([$match->ulid])
        ->and(listedIds('search=9171234567'))->toBe([$match->ulid]);
});

it('filters by the location-local day a request came in, and counts with the filter on', function () {
    // 1 and 2 December in Perth (UTC+8): 23:30 on the 1st is 15:30 UTC; 00:30 on the 2nd is 16:30 UTC on the 1st.
    BookingRequest::factory()->create(['created_at' => '2026-12-01 15:30:00']);
    $second = BookingRequest::factory()->create(['created_at' => '2026-12-01 16:30:00']);
    BookingRequest::factory()->declined()->create(['created_at' => '2026-12-01 17:00:00']);
    BookingRequest::factory()->declined()->create(['created_at' => '2026-12-03 02:00:00']);

    $response = $this->getJson('/api/v1/admin/bookings?requested_from=2026-12-02&requested_to=2026-12-02')->assertOk();

    expect(array_column($response->json('data'), 'id'))->toBe([$second->ulid])
        ->and($response->json('meta.counts'))->toBe(['pending' => 1, 'confirmed' => 0, 'declined' => 1, 'cancelled' => 0]);
});

it('filters by the slot\'s location-local day', function () {
    BookingRequest::factory()->confirmed('2026-12-08 09:00')->create();
    $match = BookingRequest::factory()->confirmed('2026-12-09 23:30')->create();
    BookingRequest::factory()->confirmed('2026-12-10 00:30')->create();

    expect(listedIds('status=confirmed&slot_from=2026-12-09&slot_to=2026-12-09'))->toBe([$match->ulid]);
});

it('shows the same day\'s other confirmed bookings: the slot\'s day, or the preferred day while pending', function () {
    $mine = BookingRequest::factory()->confirmed('2026-12-08 09:00')->create();
    $other = BookingRequest::factory()->confirmed('2026-12-08 14:00')->create();
    BookingRequest::factory()->confirmed('2026-12-09 09:00')->create();
    $pending = BookingRequest::factory()->create(['preferred_date' => '2026-12-08']);

    expect(array_column($this->getJson("/api/v1/admin/bookings/{$mine->ulid}")->json('data.same_day'), 'id'))->toBe([$other->ulid])
        ->and(array_column($this->getJson("/api/v1/admin/bookings/{$pending->ulid}")->json('data.same_day'), 'id'))->toBe([$mine->ulid, $other->ulid]);
});

it('deletes a request and its booking softly, emails nothing, and the request leaves every list', function () {
    Mail::fake();
    $request = BookingRequest::factory()->confirmed('2026-12-07 15:00')->create();
    $kept = BookingRequest::factory()->create();

    $this->deleteJson("/api/v1/admin/bookings/{$request->ulid}")->assertNoContent();

    $stored = BookingRequest::withTrashed()->findOrFail($request->id);

    expect($stored->trashed())->toBeTrue()
        ->and($stored->booking()->withTrashed()->first()->trashed())->toBeTrue()
        ->and(collect($this->audit->entries)->where('event', 'booking.deleted')->count())->toBe(1);
    Mail::assertNothingSent();

    $this->getJson("/api/v1/admin/bookings/{$request->ulid}")->assertNotFound();
    $this->deleteJson("/api/v1/admin/bookings/{$request->ulid}")->assertNotFound();

    expect(listedIds('status=all'))->toBe([$kept->ulid]);
    $this->getJson('/api/v1/admin/bookings?status=all')->assertJsonPath('meta.counts.confirmed', 0);
    $this->getJson('/api/v1/admin/bookings/day?date=2026-12-07')->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/admin/bookings/summary')->assertJsonPath('data.today', []);
    expect(csvLines())->toHaveCount(2);
});

it('exports the filtered rows with values, guarded cells and an audit entry', function () {
    $confirmed = BookingRequest::factory()->confirmed('2026-12-08 09:30', 45)->create(['name' => 'Test Customer', 'created_at' => '2026-12-05 02:00:00', 'decided_by' => $this->staff->id]);
    BookingRequest::factory()->create(['name' => '=HYPERLINK("http://example.test","x")', 'created_at' => '2026-12-06 02:00:00']);
    BookingRequest::factory()->declined()->create(['name' => '+Plus', 'phone' => '-5', 'created_at' => '2026-12-04 02:00:00']);

    $lines = csvLines('status=all');
    $rows = array_map(str_getcsv(...), $lines);

    expect($lines)->toHaveCount(4)
        ->and($lines[0])->toBe('reference,status,requested_at,name,email,phone,service,preferred_date,preferred_time,slot_start,length_min,decided_by,google_sync_status')
        ->and($rows[1][3])->toBe('\'=HYPERLINK("http://example.test","x")')
        ->and($rows[2])->toBe([$confirmed->reference, 'confirmed', '2026-12-05 10:00', 'Test Customer', 'customer@example.test', '\'+1 555 000 0000', 'Consultation', '', '10:00', '2026-12-08 09:30', '45', 'Test Staff', 'off'])
        ->and($rows[3][3])->toBe('\'+Plus')
        ->and($rows[3][5])->toBe('\'-5');

    $entry = collect($this->audit->entries)->firstWhere('event', 'booking.exported');

    expect($entry['properties']['rows'])->toBe(3)
        ->and($entry['properties']['filters'])->toBe(['status' => 'all']);
});

it('exports the list\'s default filter, pending, when no status is given', function () {
    BookingRequest::factory()->create();
    BookingRequest::factory()->declined()->create();

    expect(csvLines(''))->toHaveCount(2);
});
