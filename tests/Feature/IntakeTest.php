<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Pdaleramirez\LaravelBookings\Contracts\AuditTrail;
use Pdaleramirez\LaravelBookings\Models\BookingEvent;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Tests\Fixtures\RecordingAuditTrail;

/* Storing public booking requests. */

function storedRequest(string $id): BookingRequest
{
    return BookingRequest::withTrashed()->where('ulid', $id)->firstOrFail();
}

it('stores a valid request as pending, with the consent text the form showed', function () {
    bookingSetting('booking.consent_text', 'I agree to be contacted about this test request.');

    $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->withHeader('User-Agent', 'Mozilla/5.0 (Test)')
        ->postJson('/api/v1/bookings', requestBody())
        ->assertCreated()
        ->assertHeader('Cache-Control', 'no-store, private');

    $row = storedRequest($response->json('data.id'));

    expect($response->json('data'))->toBe(['id' => $row->ulid, 'reference' => $row->reference, 'status' => 'pending'])
        ->and($row->status)->toBe('pending')
        ->and($row->channel)->toBe('email')
        ->and($row->location_id)->toBe(1)
        ->and($row->service_id)->toBeNull()
        ->and($row->service_name)->toBe('Consultation')
        ->and(substr((string) $row->preferred_time, 0, 5))->toBe('14:00')
        ->and($row->preferred_date)->toBeNull()
        ->and($row->name)->toBe('Test Customer')
        ->and($row->email)->toBe('customer@example.test')
        ->and($row->phone)->toBe('+1 555 000 0000')
        ->and($row->consent_text)->toBe('I agree to be contacted about this test request.')
        ->and($row->consented_at->toIso8601ZuluString())->toBe(now()->toIso8601ZuluString())
        ->and($row->ip_hash)->toMatch('/^[0-9a-f]{64}$/')
        ->and($row->ip_hash)->not->toBe(hash('sha256', '203.0.113.7'))
        ->and($row->getAttributes())->not->toContain('203.0.113.7')
        ->and($row->user_agent)->toBe('Mozilla/5.0 (Test)')
        ->and($row->spam_check)->toBe('off');
});

it('snapshots the service name and the preferred date', function () {
    $id = $this->postJson('/api/v1/bookings', requestBody(['service_id' => 'cleaning', 'preferred_date' => '2026-12-08', 'preferred_time' => '09:00']))
        ->assertCreated()
        ->json('data.id');

    config(['bookings.services' => [['id' => 'cleaning', 'name' => 'Cleaning and polish', 'duration_minutes' => 45]]]);
    $row = storedRequest($id);

    expect($row->service_id)->toBe('cleaning')
        ->and($row->service_name)->toBe('Cleaning')
        ->and($row->preferred_date->toDateString())->toBe('2026-12-08');
});

it('writes the requested history row', function () {
    $id = $this->postJson('/api/v1/bookings', requestBody())->assertCreated()->json('data.id');

    $events = BookingEvent::query()->where('booking_request_id', storedRequest($id)->id)->get();

    expect($events)->toHaveCount(1)
        ->and($events[0]->action)->toBe('requested')
        ->and($events[0]->from_status)->toBeNull()
        ->and($events[0]->to_status)->toBe('pending')
        ->and($events[0]->user_id)->toBeNull()
        ->and($events[0]->booking_id)->toBeNull()
        ->and($events[0]->email_status)->toBe('sent');
});

it('numbers references per month in the location\'s zone', function () {
    $first = $this->postJson('/api/v1/bookings', requestBody())->assertCreated()->json('data.reference');
    $second = $this->postJson('/api/v1/bookings', requestBody())->assertCreated()->json('data.reference');

    $this->travelTo(CarbonImmutable::parse('2027-01-04 10:00', 'Australia/Perth'));
    $january = $this->postJson('/api/v1/bookings', requestBody())->assertCreated()->json('data.reference');

    // 31 January 2027, 17:30 UTC is 1 February 01:30 in Perth.
    $this->travelTo(CarbonImmutable::parse('2027-01-31 17:30', 'UTC'));
    $february = $this->postJson('/api/v1/bookings', requestBody())->assertCreated()->json('data.reference');

    expect([$first, $second, $january, $february])->toBe(['BK-2612-0001', 'BK-2612-0002', 'BK-2701-0001', 'BK-2702-0001']);
});

it('uses the configured reference prefix and never reuses a deleted request\'s number', function () {
    bookingSetting('booking.reference_prefix', 'TS');

    $this->postJson('/api/v1/bookings', requestBody())->assertCreated();
    BookingRequest::query()->first()->delete();

    expect($this->postJson('/api/v1/bookings', requestBody())->assertCreated()->json('data.reference'))->toBe('TS-2612-0002');
});

it('takes only a version 4 UUID as the idempotency key', function (string $key) {
    $this->postJson('/api/v1/bookings', requestBody(['idempotency_key' => $key]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('idempotency_key');
})->with(['version 1' => ['c232ab00-9414-11ec-b3c8-9f6bdeced846'], 'version 7' => ['01890a5d-ac96-774b-bcce-b302099a8057']]);

it('accepts the contact number forms it allows', function (string $phone) {
    $this->postJson('/api/v1/bookings', requestBody(['phone' => $phone]))->assertCreated();
})->with(['(030) 1234 5678', '+49 (30) 1234 5678', '030-123-4567', '+15550000000']);

it('refuses other contact numbers', function (string $phone) {
    $this->postJson('/api/v1/bookings', requestBody(['phone' => $phone]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.phone.0', 'Please check the contact number.');
})->with(['12345', '+1 555 000 0000 0000 00', '030 123 4567 ext 2', '++1 555 000 0000']);

it('refuses invalid fields with a message on the field', function (array $body, string $field, string $message) {
    $this->postJson('/api/v1/bookings', requestBody($body))
        ->assertUnprocessable()
        ->assertJsonPath("errors.{$field}.0", $message);
})->with([
    'no name' => [['name' => ''], 'name', 'Please enter your name.'],
    'bad email' => [['email' => 'not-an-email'], 'email', 'Please enter a valid email address.'],
    'time not offered' => [['preferred_time' => '07:00'], 'preferred_time', 'Please choose a time from the list.'],
    'date in the past' => [['preferred_date' => '2026-12-06'], 'preferred_date', 'Please choose today or a later date.'],
    'date too far' => [['preferred_date' => '2027-12-31'], 'preferred_date', 'Please choose a date closer to today.'],
    'unknown service' => [['service_id' => 'whitening'], 'service_id', 'Please choose a service from the list.'],
    'no consent' => [['consent' => false], 'consent', 'Please tick the box to agree.'],
]);

it('refuses a day the location is closed', function () {
    config(['bookings.location.hours' => [['day' => 'tue', 'open' => null, 'close' => null, 'closed' => true], ['day' => 'wed', 'open' => '09:00', 'close' => '17:00', 'closed' => false]]]);

    $this->postJson('/api/v1/bookings', requestBody(['preferred_date' => '2026-12-08']))
        ->assertJsonPath('errors.preferred_date.0', 'We\'re closed on that day. Please pick another.');
    $this->postJson('/api/v1/bookings', requestBody(['preferred_date' => '2026-12-09']))->assertCreated();
});

it('answers a filled honeypot like a success, with a real-looking reference, and keeps nothing', function () {
    $audit = new RecordingAuditTrail;
    app()->instance(AuditTrail::class, $audit);

    $response = $this->postJson('/api/v1/bookings', requestBody(['company' => 'Acme']))->assertCreated();

    expect($response->json('data.reference'))->toMatch('/^BK-2612-\d{4}$/')
        ->and($response->json('data.reference'))->not->toEndWith('-0000')
        ->and($response->json('data.status'))->toBe('pending')
        ->and(BookingRequest::withTrashed()->count())->toBe(0)
        ->and($audit->entries)->toBe([]);
});

it('answers a bot that fills the honeypot and every other field wrongly like a success', function () {
    $this->postJson('/api/v1/bookings', ['company' => 'Acme Corp', 'name' => '', 'email' => 'not-an-email', 'preferred_time' => 'whenever', 'consent' => 'yes please'])
        ->assertCreated()
        ->assertJsonStructure(['data' => ['id', 'reference', 'status']]);

    expect(BookingRequest::withTrashed()->count())->toBe(0);
});

it('records booking.requested without the visitor\'s client or personal data', function () {
    $audit = new RecordingAuditTrail;
    app()->instance(AuditTrail::class, $audit);

    $id = $this->postJson('/api/v1/bookings', requestBody())->assertCreated()->json('data.id');

    expect($audit->entries)->toHaveCount(1)
        ->and($audit->entries[0]['event'])->toBe('booking.requested')
        ->and($audit->entries[0]['subject']->is(storedRequest($id)))->toBeTrue()
        ->and($audit->entries[0]['recordClient'])->toBeFalse()
        ->and(array_keys($audit->entries[0]['properties']))->toBe(['reference', 'spam_check'])
        ->and(json_encode($audit->entries[0]['properties']))->not->toContain('customer@example.test');
});

it('answers 503 without a location, whatever the body', function (array $body) {
    config(['bookings.location' => null]);

    $this->postJson('/api/v1/bookings', $body)->assertStatus(503)->assertJsonPath('code', 'unavailable');

    expect(BookingRequest::withTrashed()->count())->toBe(0);
})->with(['a valid body' => [fn () => requestBody()], 'an empty body' => [[]]]);

it('answers 503 and logs no personal data when storing keeps failing', function () {
    BookingRequest::creating(fn () => throw new QueryException('testing', 'insert into booking_requests', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction')));
    Log::spy();

    $this->postJson('/api/v1/bookings', requestBody())->assertStatus(503)->assertJsonPath('code', 'unavailable');

    expect(BookingRequest::withTrashed()->count())->toBe(0);
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []) => ! str_contains($message.json_encode($context), 'customer@example.test')
        && ! str_contains($message.json_encode($context), 'Test Customer'));
});

it('refuses a body over 8 KB with 413 and a body that isn\'t JSON with 415', function () {
    $this->postJson('/api/v1/bookings', requestBody(['name' => str_repeat('a', 9000)]))
        ->assertStatus(413)
        ->assertJsonPath('code', 'payload_too_large')
        ->assertHeader('Cache-Control', 'no-store, private');

    $this->post('/api/v1/bookings', requestBody(), ['Accept' => 'application/json'])
        ->assertStatus(415)
        ->assertJsonPath('code', 'unsupported_media_type');

    expect(BookingRequest::withTrashed()->count())->toBe(0);
});
