<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Mail;
use Pdaleramirez\LaravelBookings\Mail\BookingEmail;
use Pdaleramirez\LaravelBookings\Models\BookingEvent;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;

/*
 * An address that passes email validation but holds a control character (a quoted local part can escape a
 * line feed) is refused by the public form, and treated as no address everywhere an email would go.
 */

const UNSAFE_ADDRESS = "\"a\\\nEND:VEVENT\"@example.test";

it('refuses an address with a control character on the public form', function (string $email) {
    $this->postJson('/api/v1/bookings', requestBody(['email' => $email]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');
})->with([
    'a quoted line feed' => [UNSAFE_ADDRESS],
    'a carriage return' => ["customer\r@example.test"],
    'DEL' => ["customer\x7F@example.test"],
]);

it('accepts a stored request with such an address, emailing nothing and leaving its row at none', function () {
    Mail::fake();
    $this->actingAs(staff());
    $request = BookingRequest::factory()->create(['email' => UNSAFE_ADDRESS]);

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/accept", ['date' => '2026-12-08', 'time' => '09:30', 'length_min' => 60, 'customer_id' => null])
        ->assertOk()
        ->assertJsonPath('data.status', 'confirmed');

    Mail::assertNotSent(BookingEmail::class, fn (BookingEmail $mail) => $mail->templateKey === 'booking.confirmed');
    expect(BookingEvent::query()->where('action', 'confirmed')->sole()->email_status)->toBe('none');
});

it('answers 409 to a resend for such an address', function () {
    Mail::fake();
    $this->actingAs(staff());
    $request = BookingRequest::factory()->create(['email' => UNSAFE_ADDRESS]);
    $event = BookingEvent::factory()->for($request, 'bookingRequest')->create(['action' => 'requested', 'to_status' => 'pending', 'email_status' => 'failed']);

    $this->postJson("/api/v1/admin/bookings/{$request->ulid}/events/{$event->id}/resend-email")
        ->assertStatus(409)
        ->assertJsonPath('code', 'nothing_to_retry');

    Mail::assertNothingSent();
});
