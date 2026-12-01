<?php

declare(strict_types=1);

use Pdaleramirez\LaravelBookings\Models\Booking;
use Pdaleramirez\LaravelBookings\Models\BookingEvent;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Models\CalendarConnection;
use Pdaleramirez\LaravelBookings\Models\Customer;

/* The admin API in the package's words. */

const LIST_KEYS = ['id', 'reference', 'status', 'name', 'email', 'phone', 'service', 'preferred_date', 'preferred_time', 'requested_at', 'slot', 'google_sync_status', 'email_status', 'timezone'];

const DETAIL_KEYS = [...LIST_KEYS, 'consent', 'spam_check', 'location', 'customer', 'customer_candidates', 'suggested', 'decline_reason', 'cancel_reason', 'history', 'same_day', 'can'];

beforeEach(function () {
    $this->actingAs($this->staff = staff());
});

// List and detail

it('lists pending requests oldest first, with counts per status', function () {
    $older = BookingRequest::factory()->create(['created_at' => now()->subDays(2)]);
    $newer = BookingRequest::factory()->create(['created_at' => now()->subDay()]);
    BookingRequest::factory()->confirmed()->create();
    BookingRequest::factory()->declined()->create();
    BookingRequest::factory()->cancelled()->create();

    $response = $this->getJson('/api/v1/admin/bookings')->assertOk();

    expect(array_column($response->json('data'), 'id'))->toBe([$older->ulid, $newer->ulid])
        ->and($response->json('meta.counts'))->toBe(['pending' => 2, 'confirmed' => 1, 'declined' => 1, 'cancelled' => 1])
        ->and(array_keys($response->json('data.0')))->toBe(LIST_KEYS);

    $this->getJson('/api/v1/admin/bookings?status=all')->assertJsonCount(5, 'data');
    $this->getJson('/api/v1/admin/bookings?status=confirmed')->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'confirmed');
});

it('searches by reference, name, email or phone', function () {
    BookingRequest::factory()->create(['name' => 'Findme Customer']);
    BookingRequest::factory()->create();

    $this->getJson('/api/v1/admin/bookings?search=findme')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Findme Customer');
});

it('shows a confirmed request\'s booking in the list', function () {
    $request = BookingRequest::factory()->confirmed('2026-12-08 09:30', 60)->create();

    $this->getJson('/api/v1/admin/bookings?status=confirmed')
        ->assertJsonPath('data.0.id', $request->ulid)
        ->assertJsonPath('data.0.slot', ['starts_at' => '2026-12-08T01:30:00Z', 'ends_at' => '2026-12-08T02:30:00Z', 'length_min' => 60])
        ->assertJsonPath('data.0.timezone', 'Australia/Perth');
});

it('shows a booking with the package\'s field names', function () {
    $customer = Customer::factory()->create(['first_name' => 'Test', 'last_name' => 'Customer', 'customer_no' => 'CUS-000001']);
    $request = BookingRequest::factory()->confirmed('2026-12-08 09:30', 60)->create(['customer_id' => $customer->id, 'service_id' => 'cleaning', 'service_name' => 'Cleaning']);
    BookingEvent::factory()->for($request, 'bookingRequest')->create(['action' => 'confirmed', 'from_status' => 'pending', 'to_status' => 'confirmed', 'note_to_customer' => 'See you soon.', 'user_id' => $this->staff->id, 'email_status' => 'sent']);

    $data = $this->getJson("/api/v1/admin/bookings/{$request->ulid}")->assertOk()->json('data');

    expect(array_keys($data))->toBe(DETAIL_KEYS)
        ->and($data['location'])->toBe(['id' => 1, 'name' => 'Test Location'])
        ->and($data['customer'])->toBe(['id' => $customer->ulid, 'customer_no' => 'CUS-000001', 'name' => 'Test Customer'])
        ->and($data['customer_candidates'])->toBe([])
        ->and($data['service'])->toBe(['id' => 'cleaning', 'name' => 'Cleaning'])
        ->and($data['history'][0]['note_to_customer'])->toBe('See you soon.')
        ->and($data['history'][0]['user'])->toBe(['id' => $this->staff->id, 'name' => 'Test Staff'])
        ->and($data['can'])->toBe(['accept' => false, 'decline' => false, 'reschedule' => true, 'cancel' => true, 'delete' => true, 'retry_calendar' => false, 'retry_email' => false]);
});

it('suggests the preferred day and time, and the service\'s length', function () {
    $request = BookingRequest::factory()->create(['preferred_date' => '2026-12-09', 'preferred_time' => '15:00', 'service_id' => 'cleaning']);
    $consultation = BookingRequest::factory()->create(['preferred_date' => null, 'preferred_time' => '10:00', 'service_id' => null]);

    $this->getJson("/api/v1/admin/bookings/{$request->ulid}")->assertJsonPath('data.suggested', ['date' => '2026-12-09', 'time' => '15:00', 'length_min' => 45]);
    $this->getJson("/api/v1/admin/bookings/{$consultation->ulid}")->assertJsonPath('data.suggested', ['date' => '2026-12-08', 'time' => '10:00', 'length_min' => 60]);
});

it('answers 404 for an unknown booking', function () {
    $this->getJson('/api/v1/admin/bookings/01jeb2c3d4e5f6g7h8j9k0m1n2')->assertNotFound();
    $this->deleteJson('/api/v1/admin/bookings/01jeb2c3d4e5f6g7h8j9k0m1n2')->assertNotFound();
});

it('answers a delete with 204 and soft-deletes the request', function () {
    $request = BookingRequest::factory()->create();

    $this->deleteJson("/api/v1/admin/bookings/{$request->ulid}")->assertNoContent();

    expect($request->fresh()->trashed())->toBeTrue();
});

// Decisions

it('accepts a pending request and saves it', function () {
    $request = BookingRequest::factory()->create();

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/accept", ['date' => '2026-12-08', 'time' => '09:30', 'length_min' => 60, 'customer_id' => null, 'note_to_customer' => 'See you.'])
        ->assertOk()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.slot.starts_at', '2026-12-08T01:30:00Z')
        ->assertJsonPath('clashes', []);

    expect($request->fresh()->status)->toBe('accepted')
        ->and(Booking::query()->count())->toBe(1);
});

it('validates the accept body', function (array $body, string $field, ?string $message) {
    $request = BookingRequest::factory()->create();

    $response = $this->postJson("/api/v1/admin/bookings/{$request->ulid}/accept", [...['date' => '2026-12-08', 'time' => '09:30', 'length_min' => 60, 'customer_id' => null], ...$body])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    if ($message !== null) {
        expect($response->json("errors.{$field}.0"))->toBe($message);
    }
})->with([
    'an unknown customer' => [['customer_id' => '01jeb2c3d4e5f6g7h8j9k0m1n2'], 'customer_id', 'Choose a customer from the list, or a new customer.'],
    'in the past' => [['date' => '2026-12-07', 'time' => '09:00'], 'date', 'That time is in the past.'],
    'too short' => [['length_min' => 4], 'length_min', 'Choose a length between 5 minutes and 8 hours.'],
    'too long' => [['length_min' => 481], 'length_min', 'Choose a length between 5 minutes and 8 hours.'],
    'note too long' => [['note_to_customer' => str_repeat('a', 1001)], 'note_to_customer', null],
]);

it('needs the customer_id key on accept, null for a new customer', function () {
    $request = BookingRequest::factory()->create();

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/accept", ['date' => '2026-12-08', 'time' => '09:30', 'length_min' => 60])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('customer_id');
});

it('takes an existing customer on accept', function () {
    $customer = Customer::factory()->create();
    $request = BookingRequest::factory()->create();

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/accept", ['date' => '2026-12-08', 'time' => '09:30', 'length_min' => 60, 'customer_id' => $customer->ulid])
        ->assertOk()
        ->assertJsonPath('data.customer.id', $customer->ulid);
});

it('declines, reschedules and cancels, saving each', function () {
    $pending = BookingRequest::factory()->create();
    $confirmed = BookingRequest::factory()->confirmed('2026-12-08 09:30', 60)->create();

    $this->postJson("/api/v1/admin/bookings/{$pending->ulid}/decline", ['reason' => 'Fully booked', 'note_to_customer' => 'Please pick another day.'])
        ->assertOk()->assertJsonPath('data.status', 'declined')->assertJsonPath('data.decline_reason', 'Fully booked');
    $this->postJson("/api/v1/admin/bookings/{$confirmed->ulid}/reschedule", ['date' => '2026-12-09', 'time' => '10:00', 'length_min' => 30])
        ->assertOk()->assertJsonPath('data.slot.starts_at', '2026-12-09T02:00:00Z')->assertJsonPath('clashes', []);
    $this->postJson("/api/v1/admin/bookings/{$confirmed->ulid}/cancel", ['reason' => 'Customer asked'])
        ->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancel_reason', 'Customer asked');

    expect($pending->fresh()->status)->toBe('declined')
        ->and($confirmed->fresh()->booking->status)->toBe('cancelled');
});

it('needs a reason to decline or cancel', function () {
    $request = BookingRequest::factory()->create();

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/decline", [])
        ->assertUnprocessable()
        ->assertJsonPath('errors.reason.0', 'Give a short reason. Staff see it; the customer doesn\'t.');
});

it('refuses an action the status doesn\'t allow with 409', function (string $state, string $action, array $body, string $status, string $message) {
    $request = $state === 'pending' ? BookingRequest::factory()->create() : BookingRequest::factory()->{$state}()->create();

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/{$action}", $body)
        ->assertStatus(409)
        ->assertJsonPath('code', 'invalid_transition')
        ->assertJsonPath('status', $status)
        ->assertJsonPath('message', $message);
})->with([
    ['confirmed', 'accept', ['date' => '2026-12-08', 'time' => '09:30', 'length_min' => 60, 'customer_id' => null], 'confirmed', 'This booking is already confirmed.'],
    ['pending', 'cancel', ['reason' => 'Test'], 'pending', 'This booking is still pending.'],
    ['declined', 'reschedule', ['date' => '2026-12-08', 'time' => '09:30', 'length_min' => 60], 'declined', 'This booking was declined.'],
    ['cancelled', 'decline', ['reason' => 'Test'], 'cancelled', 'This booking was cancelled.'],
]);

it('queues a calendar retry only for a failed sync', function () {
    $failed = BookingRequest::factory()->confirmed()->create();
    $failed->booking->update(['google_sync_status' => 'failed']);
    $fine = BookingRequest::factory()->confirmed()->create();

    $this->postJson("/api/v1/admin/bookings/{$failed->ulid}/calendar-sync")->assertStatus(202)->assertJsonPath('code', 'queued');
    $this->postJson("/api/v1/admin/bookings/{$fine->ulid}/calendar-sync")->assertStatus(409)->assertJsonPath('code', 'nothing_to_retry');
});

it('queues an email resend only for the latest event when it failed', function () {
    $request = BookingRequest::factory()->create();
    $earlier = BookingEvent::factory()->for($request, 'bookingRequest')->create(['email_status' => 'failed']);
    $latest = BookingEvent::factory()->for($request, 'bookingRequest')->create(['email_status' => 'failed']);

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/events/{$latest->id}/resend-email")->assertStatus(202);
    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/events/{$earlier->id}/resend-email")->assertStatus(409);
    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/events/999999/resend-email")->assertNotFound();
});

// Day, summary, export

it('lists the location\'s confirmed bookings of a day', function () {
    $shown = BookingRequest::factory()->confirmed('2026-12-08 09:30', 60)->create(['name' => 'Day Customer']);
    $moving = BookingRequest::factory()->confirmed('2026-12-08 11:00', 30)->create();
    BookingRequest::factory()->confirmed('2026-12-09 09:30', 60)->create();
    BookingRequest::factory()->cancelled('2026-12-08 13:00', 60)->create();

    $this->getJson("/api/v1/admin/bookings/day?date=2026-12-08&except={$moving->ulid}")
        ->assertOk()
        ->assertExactJson(['data' => [[
            'id' => $shown->ulid,
            'reference' => $shown->reference,
            'name' => 'Day Customer',
            'starts_at' => '2026-12-08T01:30:00Z',
            'ends_at' => '2026-12-08T02:30:00Z',
        ]], 'timezone' => 'Australia/Perth']);
});

it('summarises pending requests, today, the calendar, email and spam protection', function () {
    BookingRequest::factory()->create(['created_at' => now()->subHours(3)]);
    BookingRequest::factory()->confirmed('2026-12-07 15:00', 60)->create(['service_name' => 'Cleaning']);
    bookingSetting('integrations.turnstile_secret_key', 'test-secret');

    $data = $this->getJson('/api/v1/admin/bookings/summary')->assertOk()->json('data');

    expect(array_keys($data))->toBe(['pending_count', 'oldest_pending_at', 'today', 'calendar', 'email', 'spam_check'])
        ->and($data['pending_count'])->toBe(1)
        ->and($data['today'])->toHaveCount(1)
        ->and($data['today'][0]['service'])->toBe('Cleaning')
        ->and($data['calendar'])->toBe(['status' => 'not_connected', 'failed_count' => 0])
        ->and($data['email'])->toBe(['failed_count_7d' => 0])
        ->and($data['spam_check'])->toBe('on');
});

it('exports a CSV named after the location\'s date', function () {
    $response = $this->get('/api/v1/admin/bookings/export')->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('text/csv')
        ->and($response->headers->get('Content-Disposition'))->toContain('bookings-2026-12-07.csv')
        ->and($response->streamedContent())->toStartWith('reference,status,requested_at,name,email,phone,service,preferred_date,preferred_time,slot_start,length_min,decided_by,google_sync_status');
});

// Email templates

it('lists the five customer emails with generic placeholders', function () {
    $data = $this->getJson('/api/v1/admin/email-templates')->assertOk()->json('data');

    expect(array_column($data, 'key'))->toBe(['booking.received', 'booking.confirmed', 'booking.declined', 'booking.rescheduled', 'booking.cancelled'])
        ->and($data[1]['placeholders'])->toBe(['customer_name', 'service', 'reference', 'location_name', 'location_address', 'location_phone', 'sender_name', 'booking_time'])
        ->and($data[3]['placeholders'])->toContain('previous_booking_time')
        ->and($data[1]['is_default'])->toBeTrue()
        ->and(json_encode($data))->toContain('{customer_name}');
});

it('lets the host change the default wording', function () {
    config(['bookings.templates.defaults' => ['booking.confirmed' => ['label' => 'Visit confirmed', 'subject' => 'See you on {booking}']]]);

    $this->getJson('/api/v1/admin/email-templates')
        ->assertJsonPath('data.1.label', 'Visit confirmed')
        ->assertJsonPath('data.1.subject', 'See you on {booking}');
});

it('validates an edited template\'s rich text', function (array $body, bool $ok) {
    $response = $this->putJson('/api/v1/admin/email-templates', ['key' => 'booking.confirmed', 'subject' => 'Confirmed {booking_time}', 'body' => $body]);

    $ok ? $response->assertOk()->assertJsonPath('data.is_default', false) : $response->assertUnprocessable()->assertJsonValidationErrors('body');
})->with([
    'a paragraph' => [['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hi {customer_name}, see you soon.']]]]], true],
    'a heading 2 and a list' => [['type' => 'doc', 'content' => [['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Details']]], ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Bring your card', 'marks' => [['type' => 'bold']]]]]]]]]]], true],
    'a heading 1' => [['type' => 'doc', 'content' => [['type' => 'heading', 'attrs' => ['level' => 1], 'content' => [['type' => 'text', 'text' => 'Big']]]]], false],
    'a script link' => [['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'x', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]]]]]]], false],
    'an image' => [['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['src' => 'https://example.test/x.png']]]], false],
    'no text' => [['type' => 'doc', 'content' => [['type' => 'paragraph']]], false],
]);

it('refuses an unknown template key, resets to the default and sends a test', function () {
    $this->putJson('/api/v1/admin/email-templates', ['key' => 'booking.unknown', 'subject' => 'x', 'body' => ['type' => 'doc', 'content' => []]])
        ->assertUnprocessable()
        ->assertJsonPath('errors.key.0', 'Choose one of the customer emails.');

    $this->postJson('/api/v1/admin/email-templates/reset', ['key' => 'booking.declined'])
        ->assertOk()
        ->assertJsonPath('data.is_default', true);

    $this->postJson('/api/v1/admin/email-templates/test', ['key' => 'booking.declined'])->assertStatus(202);
});

// Google Calendar

it('reports Google Calendar as not connected, then the connection', function () {
    $this->getJson('/api/v1/admin/integrations/google')
        ->assertExactJson(['data' => ['status' => 'not_connected', 'account_email' => null, 'calendar_name' => null, 'connected_at' => null, 'connected_by' => null]]);

    CalendarConnection::factory()->create(['status' => 'connected', 'account_email' => 'calendar@example.test', 'calendar_name' => 'Bookings', 'connected_by' => $this->staff->id, 'connected_at' => now()]);

    $this->getJson('/api/v1/admin/integrations/google')
        ->assertJsonPath('data.status', 'connected')
        ->assertJsonPath('data.account_email', 'calendar@example.test')
        ->assertJsonPath('data.connected_by', ['id' => $this->staff->id, 'name' => 'Test Staff']);
});
