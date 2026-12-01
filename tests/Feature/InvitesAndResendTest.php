<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Pdaleramirez\LaravelBookings\Contracts\AuditTrail;
use Pdaleramirez\LaravelBookings\Jobs\SendBookingEmail;
use Pdaleramirez\LaravelBookings\Mail\BookingEmail;
use Pdaleramirez\LaravelBookings\Models\BookingEvent;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Models\Message;
use Pdaleramirez\LaravelBookings\Tests\Fixtures\RecordingAuditTrail;

/* The invites on the customer's emails, and resending a booking's latest email after it failed. */

beforeEach(function () {
    $this->actingAs(staff());
    config(['mail.from.address' => 'bookings@example.test']);
    bookingSetting('booking.sender_name', 'Test Location Team');
    app()->instance(AuditTrail::class, $this->audit = new RecordingAuditTrail);
});

function mailed(string $key): BookingEmail
{
    return Mail::sent(BookingEmail::class, fn (BookingEmail $mail) => $mail->templateKey === $key)->last();
}

/** @return array{data: string, name: string, options: array<string, mixed>}|null */
function invite(BookingEmail $mail): ?array
{
    return $mail->rawAttachments[0] ?? null;
}

function inviteLines(BookingEmail $mail): array
{
    return explode("\r\n", str_replace("\r\n ", '', (string) invite($mail)['data']));
}

function accepted(): BookingRequest
{
    $request = BookingRequest::factory()->create();
    test()->postJson("/api/v1/admin/bookings/{$request->ulid}/accept", ['date' => '2026-12-08', 'time' => '09:30', 'length_min' => 60, 'customer_id' => null])->assertOk();

    return $request->fresh();
}

it('attaches a request invite to the confirmed email', function () {
    Mail::fake();
    $request = accepted();
    $mail = mailed('booking.confirmed');

    expect(invite($mail)['name'])->toBe('booking.ics')
        ->and(invite($mail)['options']['mime'])->toBe('text/calendar; charset=UTF-8; method=REQUEST')
        ->and(inviteLines($mail))->toContain(
            'METHOD:REQUEST',
            'SEQUENCE:0',
            'DTSTART:20261208T013000Z',
            "UID:booking-{$request->booking->ulid}@localhost",
            'SUMMARY:Consultation at Test Location',
            'LOCATION:Test Location\, 1 Example Street',
            'ORGANIZER;CN=Test Location Team:mailto:desk@example.test',
            'ATTENDEE;CN=Test Customer;PARTSTAT=ACCEPTED;RSVP=FALSE:mailto:customer@example.test',
        )
        ->and($mail->rawAttachments)->toHaveCount(1);
});

it('keeps the UID and raises the sequence on a reschedule, then cancels with METHOD:CANCEL', function () {
    Mail::fake();
    $request = accepted();
    $uid = "UID:booking-{$request->booking->ulid}@localhost";

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/reschedule", ['date' => '2026-12-09', 'time' => '14:00', 'length_min' => 30])->assertOk();
    $moved = mailed('booking.rescheduled');

    expect(inviteLines($moved))->toContain('METHOD:REQUEST', $uid, 'SEQUENCE:1', 'DTSTART:20261209T060000Z', 'DTEND:20261209T063000Z');

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/cancel", ['reason' => 'Asked by phone'])->assertOk();
    $cancelled = mailed('booking.cancelled');

    expect(invite($cancelled)['options']['mime'])->toBe('text/calendar; charset=UTF-8; method=CANCEL')
        ->and(inviteLines($cancelled))->toContain('METHOD:CANCEL', 'STATUS:CANCELLED', $uid, 'SEQUENCE:2');
});

it('attaches nothing to the received and declined emails', function () {
    Mail::fake();
    $request = BookingRequest::factory()->create();

    $this->postJson('/api/v1/bookings', requestBody())->assertCreated();
    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/decline", ['reason' => 'Fully booked'])->assertOk();

    expect(mailed('booking.received')->rawAttachments)->toBe([])
        ->and(mailed('booking.declined')->rawAttachments)->toBe([]);
});

it('attaches no invite when the setting is off', function () {
    Mail::fake();
    bookingSetting('booking.attach_ics', false);

    accepted();

    expect(mailed('booking.confirmed')->rawAttachments)->toBe([]);
});

it('uses the configured file name and replies-to as the organizer', function () {
    Mail::fake();
    config(['bookings.ics.filename' => 'visit.ics']);
    bookingSetting('booking.reply_to', ['front@example.test']);

    accepted();

    expect(invite(mailed('booking.confirmed'))['name'])->toBe('visit.ics')
        ->and(inviteLines(mailed('booking.confirmed')))->toContain('ORGANIZER;CN=Test Location Team:mailto:front@example.test');
});

it('carries the invite in the queued job', function () {
    Queue::fake();
    accepted();

    $job = Queue::pushed(SendBookingEmail::class, fn (SendBookingEmail $job) => $job->templateKey === 'booking.confirmed')->first();

    expect($job->attachment['name'])->toBe('booking.ics')
        ->and($job->attachment['data'])->toContain('METHOD:REQUEST');
});

// Resend

it('resends the latest failed email: a new row, sent, the event back to sent, and an audit entry', function () {
    Mail::fake();
    $request = accepted();
    $event = BookingEvent::query()->where('action', 'confirmed')->sole();
    $event->update(['email_status' => 'failed']);
    Message::query()->where('template_key', 'booking.confirmed')->update(['status' => 'failed']);

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/events/{$event->id}/resend-email")
        ->assertStatus(202)
        ->assertJsonPath('code', 'queued');

    $rows = Message::query()->where('template_key', 'booking.confirmed')->orderBy('id')->get();
    $entry = collect($this->audit->entries)->firstWhere('event', 'booking.email_resent');

    expect($rows->pluck('status')->all())->toBe(['failed', 'sent'])
        ->and($event->fresh()->email_status)->toBe('sent')
        ->and(Mail::sent(BookingEmail::class, fn (BookingEmail $mail) => $mail->templateKey === 'booking.confirmed'))->toHaveCount(2)
        ->and(inviteLines(mailed('booking.confirmed')))->toContain('METHOD:REQUEST', 'SEQUENCE:0')
        ->and($entry['properties'])->toBe(['reference' => $request->reference, 'event_id' => $event->id, 'template_key' => 'booking.confirmed']);
});

it('resends a failed request-received email to the customer only', function () {
    Mail::fake();
    bookingSetting('booking.notification_emails', ['desk@example.test']);
    $id = $this->postJson('/api/v1/bookings', requestBody())->assertCreated()->json('data.id');
    $event = BookingEvent::query()->sole();
    $event->update(['email_status' => 'failed']);

    $this->postJson("/api/v1/admin/bookings/{$id}/events/{$event->id}/resend-email")->assertStatus(202);

    expect(Mail::sent(BookingEmail::class, fn (BookingEmail $mail) => $mail->templateKey === 'booking.received'))->toHaveCount(2)
        ->and(Mail::sent(BookingEmail::class, fn (BookingEmail $mail) => $mail->templateKey === 'booking.notification'))->toHaveCount(1);
});

it('resends a rescheduled email with the previous time and the note it had', function () {
    Mail::fake();
    $request = accepted();
    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/reschedule", ['date' => '2026-12-09', 'time' => '14:00', 'length_min' => 30, 'note_to_customer' => 'Sorry for the change.'])->assertOk();
    $event = BookingEvent::query()->where('action', 'rescheduled')->sole();
    $event->update(['email_status' => 'failed']);

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/events/{$event->id}/resend-email")->assertStatus(202);

    expect(mailed('booking.rescheduled')->text)->toContain('from Tuesday, December 8, 2026 at 9:30 AM to Wednesday, December 9, 2026 at 2:00 PM')
        ->toContain('Sorry for the change.')
        ->and(inviteLines(mailed('booking.rescheduled')))->toContain('SEQUENCE:1');
});

it('refuses to resend an older event\'s email or one that was sent', function () {
    Mail::fake();
    $request = accepted();
    $confirmed = BookingEvent::query()->where('action', 'confirmed')->sole();
    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/reschedule", ['date' => '2026-12-09', 'time' => '14:00', 'length_min' => 30])->assertOk();
    $rescheduled = BookingEvent::query()->where('action', 'rescheduled')->sole();
    $confirmed->update(['email_status' => 'failed']);

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/events/{$confirmed->id}/resend-email")
        ->assertStatus(409)->assertJsonPath('code', 'nothing_to_retry');
    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/events/{$rescheduled->id}/resend-email")
        ->assertStatus(409)->assertJsonPath('code', 'nothing_to_retry');

    expect(collect($this->audit->entries)->where('event', 'booking.email_resent'))->toHaveCount(0);
});
