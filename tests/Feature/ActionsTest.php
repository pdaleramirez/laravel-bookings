<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Pdaleramirez\LaravelBookings\Contracts\AuditTrail;
use Pdaleramirez\LaravelBookings\Mail\BookingEmail;
use Pdaleramirez\LaravelBookings\Models\Booking;
use Pdaleramirez\LaravelBookings\Models\BookingEvent;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Models\CalendarConnection;
use Pdaleramirez\LaravelBookings\Models\Customer;
use Pdaleramirez\LaravelBookings\Support\BookingActions;
use Pdaleramirez\LaravelBookings\Support\InvalidTransition;
use Pdaleramirez\LaravelBookings\Tests\Fixtures\RecordingAuditTrail;

/* Staff decisions save: accept, decline, reschedule and cancel, each with its history, audit entry and email. */

beforeEach(function () {
    $this->actingAs($this->staff = staff());
    config(['mail.from.address' => 'bookings@example.test']);
    app()->instance(AuditTrail::class, $this->audit = new RecordingAuditTrail);
});

function slotBody(array $overrides = []): array
{
    return ['date' => '2026-12-08', 'time' => '09:30', 'length_min' => 60, 'customer_id' => null, ...$overrides];
}

function requestIn(string $state, array $attributes = []): BookingRequest
{
    return $state === 'pending' ? BookingRequest::factory()->create($attributes) : BookingRequest::factory()->{$state}()->create($attributes);
}

function sentEmail(string $key): BookingEmail
{
    $sent = Mail::sent(BookingEmail::class, fn (BookingEmail $mail) => $mail->templateKey === $key);
    expect($sent)->toHaveCount(1);

    return $sent->first();
}

// The status rules

it('allows exactly the four transitions and refuses the other twelve with the status read', function (string $state, string $action, bool $allowed) {
    Mail::fake();
    $request = requestIn($state);
    $body = match ($action) {
        'accept' => slotBody(),
        'reschedule' => ['date' => '2026-12-09', 'time' => '10:00', 'length_min' => 30],
        default => ['reason' => 'Test reason'],
    };

    $response = $this->postJson("/api/v1/admin/bookings/{$request->ulid}/{$action}", $body);

    $allowed
        ? $response->assertOk()
        : $response->assertStatus(409)->assertJsonPath('code', 'invalid_transition')->assertJsonPath('status', $state);
})->with(function () {
    $allowed = ['pending.accept', 'pending.decline', 'confirmed.reschedule', 'confirmed.cancel'];

    foreach (['pending', 'confirmed', 'declined', 'cancelled'] as $state) {
        foreach (['accept', 'decline', 'reschedule', 'cancel'] as $action) {
            yield "{$action} when {$state}" => [$state, $action, in_array("{$state}.{$action}", $allowed, true)];
        }
    }
});

it('checks the status again under the lock, so a second accept of a stale copy is refused', function () {
    Mail::fake();
    $request = requestIn('pending');
    $stale = BookingRequest::query()->findOrFail($request->id);

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/accept", slotBody())->assertOk();

    expect(fn () => app(BookingActions::class)->accept($stale, [
        'starts_at' => CarbonImmutable::parse('2026-12-09 01:00', 'UTC'), 'length_min' => 30, 'customer_id' => null,
    ]))->toThrow(InvalidTransition::class);

    try {
        app(BookingActions::class)->accept($stale, ['starts_at' => CarbonImmutable::parse('2026-12-09 01:00', 'UTC'), 'length_min' => 30, 'customer_id' => null]);
    } catch (InvalidTransition $e) {
        expect($e->status)->toBe('confirmed');
    }

    expect(Booking::query()->count())->toBe(1)
        ->and(Customer::query()->count())->toBe(1);
});

it('refuses to reschedule or cancel an accepted request that has no booking', function () {
    $request = BookingRequest::factory()->create(['status' => BookingRequest::ACCEPTED]);

    $this->getJson("/api/v1/admin/bookings/{$request->ulid}")
        ->assertJsonPath('data.can.reschedule', false)
        ->assertJsonPath('data.can.cancel', false);

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/reschedule", ['date' => '2026-12-09', 'time' => '10:00', 'length_min' => 30])
        ->assertStatus(409)->assertJsonPath('code', 'invalid_transition');
    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/cancel", ['reason' => 'Test reason'])
        ->assertStatus(409)->assertJsonPath('code', 'invalid_transition');
});

// Accept

it('accepts with a new customer: the booking, the request, the history row and the confirmed email', function () {
    Mail::fake();
    $request = requestIn('pending');

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/accept", slotBody(['note_to_customer' => 'Please arrive 10 minutes early.']))
        ->assertOk()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.slot', ['starts_at' => '2026-12-08T01:30:00Z', 'ends_at' => '2026-12-08T02:30:00Z', 'length_min' => 60])
        ->assertJsonPath('data.customer.customer_no', 'CUS-000001')
        ->assertJsonPath('data.customer.name', 'Test Customer')
        ->assertJsonPath('clashes', []);

    $customer = Customer::query()->sole();
    $booking = Booking::query()->sole();
    $request->refresh();
    $event = BookingEvent::query()->where('action', 'confirmed')->sole();

    expect($customer->only(['first_name', 'last_name', 'email', 'phone', 'phone_e164']))
        ->toBe(['first_name' => 'Test', 'last_name' => 'Customer', 'email' => 'customer@example.test', 'phone' => '+1 555 000 0000', 'phone_e164' => '+15550000000'])
        ->and($booking->status)->toBe('confirmed')
        ->and($booking->source)->toBe('website')
        ->and($booking->starts_at->toIso8601ZuluString())->toBe('2026-12-08T01:30:00Z')
        ->and($booking->customer_id)->toBe($customer->id)
        ->and($booking->confirmed_at)->not->toBeNull()
        ->and($booking->created_by)->toBe($this->staff->id)
        ->and($booking->ics_uid)->toBe("booking-{$booking->ulid}@localhost")
        ->and($booking->ics_sequence)->toBe(0)
        ->and($booking->google_sync_status)->toBe('off')
        ->and($request->status)->toBe('accepted')
        ->and($request->customer_id)->toBe($customer->id)
        ->and($request->booking_id)->toBe($booking->id)
        ->and($request->decided_by)->toBe($this->staff->id)
        ->and($request->decided_at)->not->toBeNull()
        ->and($event->only(['from_status', 'to_status', 'note_to_customer', 'user_id', 'email_status']))
        ->toBe(['from_status' => 'pending', 'to_status' => 'confirmed', 'note_to_customer' => 'Please arrive 10 minutes early.', 'user_id' => $this->staff->id, 'email_status' => 'sent'])
        ->and($event->booking_id)->toBe($booking->id)
        ->and($event->new_starts_at->toIso8601ZuluString())->toBe('2026-12-08T01:30:00Z');

    $mail = sentEmail('booking.confirmed');

    expect($mail->hasTo('customer@example.test'))->toBeTrue()
        ->and($mail->subject)->toBe('Your booking is confirmed – Tuesday, December 8, 2026 at 9:30 AM')
        ->and($mail->text)->toContain("A note for you:\nPlease arrive 10 minutes early.");
});

it('marks the booking for calendar sync when Google Calendar is connected', function () {
    CalendarConnection::factory()->create(['status' => 'connected']);
    $request = requestIn('pending');

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/accept", slotBody())->assertOk()->assertJsonPath('data.google_sync_status', 'pending');
});

it('accepts with an existing customer and creates none', function () {
    $customer = Customer::factory()->create(['customer_no' => 'CUS-000004']);
    $request = requestIn('pending');

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/accept", slotBody(['customer_id' => $customer->ulid]))->assertOk();

    expect(Customer::query()->count())->toBe(1)
        ->and($request->fresh()->customer_id)->toBe($customer->id)
        ->and(Booking::query()->sole()->customer_id)->toBe($customer->id);
});

it('numbers a new customer after the owner\'s highest number', function () {
    Customer::factory()->create(['customer_no' => 'CUS-000007']);
    $request = requestIn('pending', ['email' => 'other@example.test']);

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/accept", slotBody())->assertOk()->assertJsonPath('data.customer.customer_no', 'CUS-000008');
});

it('splits the name at the last space', function (string $name, string $first, string $last) {
    $request = requestIn('pending', ['name' => $name]);

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/accept", slotBody())->assertOk();

    expect(Customer::query()->sole()->only(['first_name', 'last_name']))->toBe(['first_name' => $first, 'last_name' => $last]);
})->with([
    ['Test Customer', 'Test', 'Customer'],
    ['Mary Ann Example', 'Mary Ann', 'Example'],
    ['Cher', 'Cher', ''],
]);

it('stores the phone in E.164 when it can be read', function (?string $country, ?string $phone, ?string $e164) {
    config(['bookings.customers.phone_country_code' => $country]);
    $request = requestIn('pending', ['phone' => $phone]);

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/accept", slotBody())->assertOk();

    expect(Customer::query()->sole()->phone_e164)->toBe($e164);
})->with([
    'international' => [null, '+63 917 123 4567', '+639171234567'],
    'national with a country code' => ['63', '0917-123-4567', '+639171234567'],
    'national without one' => [null, '0917 123 4567', null],
    'too short' => [null, '+1 23', null],
    'none' => [null, null, null],
]);

it('lists customers with the same email or phone as candidates, best match first', function () {
    $both = Customer::factory()->create(['email' => 'CUSTOMER@example.test', 'phone_e164' => '+15550000000', 'created_at' => now()->subDays(3)]);
    $email = Customer::factory()->create(['email' => 'customer@example.test', 'phone_e164' => null, 'created_at' => now()->subDays(2)]);
    $phone = Customer::factory()->create(['email' => 'someone@example.test', 'phone_e164' => '+15550000000', 'created_at' => now()->subDay()]);
    Customer::factory()->create(['email' => 'nobody@example.test', 'phone_e164' => '+15559999999']);
    $request = requestIn('pending');

    $candidates = $this->getJson("/api/v1/admin/bookings/{$request->ulid}")->assertOk()->json('data.customer_candidates');

    expect(array_column($candidates, 'id'))->toBe([$both->ulid, $email->ulid, $phone->ulid])
        ->and(array_column($candidates, 'matched_on'))->toBe(['email_phone', 'email', 'phone'])
        ->and(array_keys($candidates[0]))->toBe(['id', 'customer_no', 'name', 'email', 'phone', 'matched_on']);
});

it('offers the customer accepted earlier to a second request with the same email', function () {
    $first = requestIn('pending');
    $this->postJson("/api/v1/admin/bookings/{$first->ulid}/accept", slotBody())->assertOk();
    $second = requestIn('pending', ['phone' => '+1 555 777 0000']);

    $this->getJson("/api/v1/admin/bookings/{$second->ulid}")
        ->assertJsonPath('data.customer_candidates.0.customer_no', 'CUS-000001')
        ->assertJsonPath('data.customer_candidates.0.matched_on', 'email');
});

it('offers at most five candidates, and none once the request is decided', function () {
    Customer::factory()->count(6)->create(['email' => 'customer@example.test']);
    $pending = requestIn('pending');
    $confirmed = requestIn('confirmed');

    $this->getJson("/api/v1/admin/bookings/{$pending->ulid}")->assertJsonCount(5, 'data.customer_candidates');
    $this->getJson("/api/v1/admin/bookings/{$confirmed->ulid}")->assertJsonCount(0, 'data.customer_candidates');
});

it('lists the overlapping confirmed bookings as clashes, and the day view shows both', function () {
    $other = requestIn('pending');
    $existing = BookingRequest::factory()->confirmed('2026-12-08 10:30', 60)->create(['name' => 'Earlier Customer']);
    BookingRequest::factory()->confirmed('2026-12-08 11:00', 30)->create();
    BookingRequest::factory()->cancelled('2026-12-08 10:00', 60)->create();

    $response = $this->postJson("/api/v1/admin/bookings/{$other->ulid}/accept", slotBody(['time' => '10:00']))->assertOk();

    expect($response->json('clashes'))->toBe([[
        'id' => $existing->ulid,
        'reference' => $existing->reference,
        'name' => 'Earlier Customer',
        'starts_at' => '2026-12-08T02:30:00Z',
        'ends_at' => '2026-12-08T03:30:00Z',
    ]]);

    $this->getJson('/api/v1/admin/bookings/day?date=2026-12-08')->assertJsonCount(3, 'data')->assertJsonPath('data.0.id', $other->ulid);
});

it('emails nothing to a request without a customer address, and its history row stays none', function () {
    Mail::fake();
    $request = requestIn('pending', ['email' => '']);

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/accept", slotBody())->assertOk();

    Mail::assertNotSent(BookingEmail::class);
    expect(BookingEvent::query()->where('action', 'confirmed')->sole()->email_status)->toBe('none');
});

// Decline, reschedule, cancel

it('declines with an internal reason the email never shows, and no attachment', function () {
    Mail::fake();
    $request = requestIn('pending');

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/decline", ['reason' => 'Internal duplicate', 'note_to_customer' => 'Please pick another week.'])
        ->assertOk()->assertJsonPath('data.status', 'declined');

    $request->refresh();
    $mail = sentEmail('booking.declined');

    expect($request->status)->toBe('declined')
        ->and($request->decline_reason)->toBe('Internal duplicate')
        ->and($request->decided_by)->toBe($this->staff->id)
        ->and(BookingEvent::query()->where('action', 'declined')->sole()->only(['from_status', 'to_status']))->toBe(['from_status' => 'pending', 'to_status' => 'declined'])
        ->and($mail->text)->toContain('Please pick another week.')->not->toContain('Internal duplicate')
        ->and($mail->html)->not->toContain('Internal duplicate')
        ->and($mail->attachments)->toBe([])
        ->and($mail->rawAttachments)->toBe([]);
});

it('refuses to reschedule to the same start', function () {
    $request = BookingRequest::factory()->confirmed('2026-12-08 09:30', 60)->create();

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/reschedule", ['date' => '2026-12-08', 'time' => '09:30', 'length_min' => 30])
        ->assertUnprocessable()
        ->assertJsonPath('errors.time.0', 'Choose a different time.');
});

it('reschedules: moves the booking, bumps the sequence and records both times', function () {
    Mail::fake();
    $request = BookingRequest::factory()->confirmed('2026-12-08 09:30', 60)->create();

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/reschedule", ['date' => '2026-12-09', 'time' => '14:00', 'length_min' => 30])
        ->assertOk()
        ->assertJsonPath('data.slot', ['starts_at' => '2026-12-09T06:00:00Z', 'ends_at' => '2026-12-09T06:30:00Z', 'length_min' => 30])
        ->assertJsonPath('clashes', []);

    $booking = $request->fresh()->booking;
    $event = BookingEvent::query()->where('action', 'rescheduled')->sole();

    expect($booking->ics_sequence)->toBe(1)
        ->and($event->only(['from_status', 'to_status']))->toBe(['from_status' => 'confirmed', 'to_status' => 'confirmed'])
        ->and($event->old_starts_at->toIso8601ZuluString())->toBe('2026-12-08T01:30:00Z')
        ->and($event->new_starts_at->toIso8601ZuluString())->toBe('2026-12-09T06:00:00Z')
        ->and(sentEmail('booking.rescheduled')->text)->toContain('from Tuesday, December 8, 2026 at 9:30 AM to Wednesday, December 9, 2026 at 2:00 PM');
});

it('cancels: the booking, the sequence, the history row and the email; then refuses a reschedule', function () {
    Mail::fake();
    $request = BookingRequest::factory()->confirmed('2026-12-08 09:30', 60)->create();

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/cancel", ['reason' => 'Asked by phone'])->assertOk()->assertJsonPath('data.status', 'cancelled');

    $booking = $request->fresh()->booking;

    expect($booking->status)->toBe('cancelled')
        ->and($booking->cancel_reason)->toBe('Asked by phone')
        ->and($booking->cancelled_at)->not->toBeNull()
        ->and($booking->ics_sequence)->toBe(1)
        ->and(BookingEvent::query()->where('action', 'cancelled')->sole()->only(['from_status', 'to_status']))->toBe(['from_status' => 'confirmed', 'to_status' => 'cancelled'])
        ->and(sentEmail('booking.cancelled')->text)->toContain('Tuesday, December 8, 2026 at 9:30 AM')->not->toContain('Asked by phone');

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/reschedule", ['date' => '2026-12-09', 'time' => '10:00', 'length_min' => 30])
        ->assertStatus(409)->assertJsonPath('status', 'cancelled');
});

it('cancels a booking that is already in the past', function () {
    $request = BookingRequest::factory()->confirmed('2026-12-01 09:30', 60)->create();

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/cancel", ['reason' => 'No-show'])->assertOk()->assertJsonPath('data.status', 'cancelled');
});

// Audit

it('records each decision in the audit trail with no personal data', function (string $state, string $action, array $body, string $event) {
    Mail::fake();
    $request = requestIn($state, ['name' => 'Private Person', 'email' => 'private@example.test', 'phone' => '+1 555 123 9876']);

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/{$action}", $body)->assertOk();

    $entries = collect($this->audit->entries)->where('event', $event)->values();
    $logged = json_encode($entries->first()['properties'] ?? null);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]['subject']->is($request))->toBeTrue()
        ->and($entries[0]['properties']['reference'])->toBe($request->reference)
        ->and($logged)->not->toContain('Private Person')
        ->not->toContain('private@example.test')
        ->not->toContain('123 9876')
        ->not->toContain('Secret reason')
        ->not->toContain('Secret note');
})->with([
    ['pending', 'accept', slotBody(['note_to_customer' => 'Secret note']), 'booking.confirmed'],
    ['pending', 'decline', ['reason' => 'Secret reason', 'note_to_customer' => 'Secret note'], 'booking.declined'],
    ['confirmed', 'reschedule', ['date' => '2026-12-09', 'time' => '10:00', 'length_min' => 30, 'note_to_customer' => 'Secret note'], 'booking.rescheduled'],
    ['confirmed', 'cancel', ['reason' => 'Secret reason'], 'booking.cancelled'],
]);
