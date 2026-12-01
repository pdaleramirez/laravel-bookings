<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Pdaleramirez\LaravelBookings\Contracts\AuditTrail;
use Pdaleramirez\LaravelBookings\Ics\IcsBuilder;
use Pdaleramirez\LaravelBookings\Ics\Invite;
use Pdaleramirez\LaravelBookings\Models\BookingEvent;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Models\Message;
use Pdaleramirez\LaravelBookings\Tests\Fixtures\RecordingAuditTrail;

/* Hardening of the calendar invite and of resending an email. */

function hardenedInvite(array $overrides = []): Invite
{
    return new Invite(...[
        'method' => 'REQUEST',
        'uid' => 'booking-01jeb2c3d4e5f6g7h8j9k0m1n2@example.test',
        'sequence' => 0,
        'start' => CarbonImmutable::parse('2026-12-08 01:30:00', 'UTC'),
        'end' => CarbonImmutable::parse('2026-12-08 02:30:00', 'UTC'),
        'summary' => 'Cleaning at Test Location',
        'location' => 'Test Location',
        'organizerEmail' => 'desk@example.test',
        'organizerName' => 'Test Location Team',
        'attendeeEmail' => 'customer@example.test',
        'attendeeName' => 'Test Customer',
        ...$overrides,
    ]);
}

it('refuses an email address with a control character, so nothing breaks out of its property', function (string $field, string $email) {
    expect(fn () => app(IcsBuilder::class)->build(hardenedInvite([$field => $email])))->toThrow(InvalidArgumentException::class);
})->with([
    'an attendee with a line feed' => ['attendeeEmail', "\"a\\\nEND:VEVENT\"@example.test"],
    'an attendee with a carriage return' => ['attendeeEmail', "customer\r@example.test"],
    'an organizer with a NUL' => ['organizerEmail', "desk\0@example.test"],
    'an organizer with DEL' => ['organizerEmail', "desk\x7F@example.test"],
]);

it('drops control characters from text and names, and keeps tabs', function () {
    $ics = app(IcsBuilder::class)->build(hardenedInvite([
        'summary' => "Clean\x07ing\tat\x00 Test\x1B Location\x7F",
        'attendeeName' => "Test\x1B Customer\x08",
    ]));
    $lines = explode("\r\n", str_replace("\r\n ", '', $ics));

    expect($lines)->toContain("SUMMARY:Cleaning\tat Test Location")
        ->toContain('ATTENDEE;CN=Test Customer;PARTSTAT=ACCEPTED;RSVP=FALSE:mailto:customer@example.test')
        ->and(preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $ics))->toBe(0);
});

it('answers 409 and records nothing when a resend has no address to send to', function () {
    Mail::fake();
    $this->actingAs(staff());
    app()->instance(AuditTrail::class, $audit = new RecordingAuditTrail);
    $request = BookingRequest::factory()->create(['email' => '']);
    $event = BookingEvent::factory()->for($request, 'bookingRequest')->create(['action' => 'requested', 'to_status' => 'pending', 'email_status' => 'failed']);

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/events/{$event->id}/resend-email")
        ->assertStatus(409)
        ->assertJsonPath('code', 'nothing_to_retry');

    expect(Message::query()->count())->toBe(0)
        ->and($audit->entries)->toBe([])
        ->and($event->fresh()->email_status)->toBe('failed');
});

it('queues a resend once: a second one while it is queued answers 409', function () {
    Queue::fake();
    $this->actingAs(staff());
    app()->instance(AuditTrail::class, $audit = new RecordingAuditTrail);
    $request = BookingRequest::factory()->create();
    $event = BookingEvent::factory()->for($request, 'bookingRequest')->create(['action' => 'requested', 'to_status' => 'pending', 'email_status' => 'failed']);

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/events/{$event->id}/resend-email")->assertStatus(202);
    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/events/{$event->id}/resend-email")
        ->assertStatus(409)
        ->assertJsonPath('code', 'nothing_to_retry');

    expect(Message::query()->count())->toBe(1)
        ->and(collect($audit->entries)->where('event', 'booking.email_resent'))->toHaveCount(1)
        ->and($event->fresh()->email_status)->toBe('queued');
});
