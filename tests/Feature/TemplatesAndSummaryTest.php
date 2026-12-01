<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Mail;
use Pdaleramirez\LaravelBookings\Contracts\AuditTrail;
use Pdaleramirez\LaravelBookings\Mail\BookingEmail;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Models\EmailTemplate;
use Pdaleramirez\LaravelBookings\Models\Message;
use Pdaleramirez\LaravelBookings\Tests\Fixtures\RecordingAuditTrail;

/* Editing, resetting and test-sending the customer emails, and the dashboard's summary. */

beforeEach(function () {
    $this->actingAs($this->staff = staff());
    config(['mail.from.address' => 'bookings@example.test']);
    app()->instance(AuditTrail::class, $this->audit = new RecordingAuditTrail);
});

function paragraphs(string ...$texts): array
{
    return ['type' => 'doc', 'content' => array_map(fn (string $text) => ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]], $texts)];
}

function saveTemplate(string $key, string $subject, array $body): Illuminate\Testing\TestResponse
{
    return test()->putJson('/api/v1/admin/email-templates', ['key' => $key, 'subject' => $subject, 'body' => $body]);
}

function auditedKeys(string $event): array
{
    return collect(test()->audit->entries)->where('event', $event)->map(fn (array $entry) => $entry['properties']['key'] ?? null)->values()->all();
}

// Save

it('saves a template, lists it as edited, and the customer\'s email uses it', function () {
    Mail::fake();

    saveTemplate('booking.received', 'Got it, {customer_name} ({reference})', paragraphs('Dear {customer_name}, thanks.'))
        ->assertOk()
        ->assertJsonPath('data.is_default', false)
        ->assertJsonPath('data.subject', 'Got it, {customer_name} ({reference})')
        ->assertJsonPath('data.updated_by', ['id' => $this->staff->id, 'name' => 'Test Staff']);

    $row = EmailTemplate::query()->sole();

    expect($row->only(['key', 'subject', 'is_active', 'updated_by']))->toBe(['key' => 'booking.received', 'subject' => 'Got it, {customer_name} ({reference})', 'is_active' => true, 'updated_by' => $this->staff->id])
        ->and(auditedKeys('email_template.updated'))->toBe(['booking.received']);

    $this->getJson('/api/v1/admin/email-templates')->assertJsonPath('data.0.is_default', false)->assertJsonPath('data.0.subject', 'Got it, {customer_name} ({reference})');

    $this->postJson('/api/v1/bookings', requestBody())->assertCreated();

    expect(Mail::sent(BookingEmail::class, fn (BookingEmail $mail) => $mail->templateKey === 'booking.received')->first()->subject)->toStartWith('Got it, Test Customer (BK-');
});

it('saves over an earlier edit, keeping one row per key', function () {
    saveTemplate('booking.confirmed', 'First {booking_time}', paragraphs('One.'))->assertOk();
    saveTemplate('booking.confirmed', 'Second {booking_time}', paragraphs('Two.'))->assertOk();

    expect(EmailTemplate::query()->pluck('subject')->all())->toBe(['Second {booking_time}']);
});

it('refuses a placeholder the email doesn\'t offer, in the subject or the body', function (string $key, string $subject, array $body, string $field, string $message) {
    saveTemplate($key, $subject, $body)
        ->assertUnprocessable()
        ->assertJsonPath("errors.{$field}.0", $message);

    expect(EmailTemplate::query()->count())->toBe(0);
})->with([
    'a booking time in the declined subject' => ['booking.declined', 'About {booking_time}', paragraphs('Hi.'), 'subject', '{booking_time} isn\'t available in this email.'],
    'a booking time in the declined body' => ['booking.declined', 'About your request', paragraphs('Hi {customer_name}, see you {booking_time}.'), 'body', '{booking_time} isn\'t available in this email.'],
    'a previous time in the confirmed subject' => ['booking.confirmed', 'Moved from {previous_booking_time}', paragraphs('Hi.'), 'subject', '{previous_booking_time} isn\'t available in this email.'],
    'an unknown name' => ['booking.received', 'Hello {nope}', paragraphs('Hi.'), 'subject', '{nope} isn\'t available in this email.'],
]);

it('accepts the host\'s placeholder names and the package\'s', function () {
    config(['bookings.templates.placeholder_aliases' => ['guest_name' => 'customer_name']]);

    saveTemplate('booking.received', 'Hi {guest_name}', paragraphs('Dear {customer_name} and {guest_name}.'))->assertOk();
});

// Reset

it('resets a template: the row goes and the default wording is back', function () {
    saveTemplate('booking.declined', 'Sorry', paragraphs('Not this time.'))->assertOk();

    $this->postJson('/api/v1/admin/email-templates/reset', ['key' => 'booking.declined'])
        ->assertOk()
        ->assertJsonPath('data.is_default', true)
        ->assertJsonPath('data.subject', 'About your booking request')
        ->assertJsonPath('data.updated_by', null);

    expect(EmailTemplate::query()->count())->toBe(0)
        ->and(auditedKeys('email_template.reset'))->toBe(['booking.declined']);
});

// Test send

it('queues a test of the template to the signed-in user, with sample values and nothing recorded as a booking email', function () {
    Mail::fake();

    $this->postJson('/api/v1/admin/email-templates/test', ['key' => 'booking.confirmed'])
        ->assertStatus(202)
        ->assertJsonPath('code', 'queued');

    $queued = Mail::queued(BookingEmail::class);

    expect($queued)->toHaveCount(1)
        ->and($queued->first()->hasTo('test-staff@example.test'))->toBeTrue()
        ->and($queued->first()->subject)->toBe('Your booking is confirmed – Tuesday, December 8, 2026 at 9:30 AM')
        ->and($queued->first()->text)->toContain('Hi Test Customer,')->toContain('Test service')
        ->and($queued->first()->queue)->toBe('bookings')
        ->and($queued->first()->rawAttachments)->toBe([])
        ->and(Message::query()->count())->toBe(0)
        ->and(auditedKeys('email_template.test_sent'))->toBe(['booking.confirmed']);
});

it('tests the saved wording when the template was edited', function () {
    Mail::fake();
    saveTemplate('booking.received', 'Edited {reference}', paragraphs('Edited body for {customer_name}.'))->assertOk();

    $this->postJson('/api/v1/admin/email-templates/test', ['key' => 'booking.received'])->assertStatus(202);

    expect(Mail::queued(BookingEmail::class)->first()->subject)->toBe('Edited BK-0000-0000')
        ->and(Mail::queued(BookingEmail::class)->first()->text)->toContain('Edited body for Test Customer.');
});

it('allows 5 test sends a minute per user, then answers 429', function () {
    Mail::fake();

    foreach (range(1, 5) as $send) {
        $this->postJson('/api/v1/admin/email-templates/test', ['key' => 'booking.received'])->assertStatus(202);
    }

    $this->postJson('/api/v1/admin/email-templates/test', ['key' => 'booking.received'])
        ->assertStatus(429)
        ->assertJsonPath('code', 'too_many_requests');

    $this->actingAs(staff('Other Staff'))->postJson('/api/v1/admin/email-templates/test', ['key' => 'booking.received'])->assertStatus(202);

    $this->travel(61)->seconds();
    $this->actingAs($this->staff)->postJson('/api/v1/admin/email-templates/test', ['key' => 'booking.received'])->assertStatus(202);

    expect(Mail::queued(BookingEmail::class))->toHaveCount(7);
});

// Summary

it('summarises pending requests, today\'s bookings in the location\'s zone with it, and failed emails this week', function () {
    BookingRequest::factory()->create(['created_at' => now()->subHours(3)]);
    BookingRequest::factory()->create(['created_at' => now()->subHours(2)]);
    // 7 December in Perth (UTC+8): 07:30 local is 23:30 UTC on 6 December.
    BookingRequest::factory()->confirmed('2026-12-07 07:30')->create(['service_name' => 'Cleaning']);
    BookingRequest::factory()->confirmed('2026-12-08 07:30')->create();
    Message::factory()->create(['status' => 'failed', 'created_at' => now()->subDays(2)]);
    Message::factory()->create(['status' => 'failed', 'created_at' => now()->subDays(9)]);

    $data = $this->getJson('/api/v1/admin/bookings/summary')->assertOk()->json('data');

    expect($data['pending_count'])->toBe(2)
        ->and($data['today'])->toHaveCount(1)
        ->and($data['today'][0]['starts_at'])->toBe('2026-12-06T23:30:00Z')
        ->and($data['today'][0]['timezone'])->toBe('Australia/Perth')
        ->and(array_keys($data['today'][0]))->toBe(['id', 'reference', 'name', 'service', 'starts_at', 'ends_at', 'timezone'])
        ->and($data['email'])->toBe(['failed_count_7d' => 1]);
});
