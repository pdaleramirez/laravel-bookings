<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\Mail;
use Pdaleramirez\LaravelBookings\Mail\BookingEmail;

/* The QA of template editing and the test send: malformed bodies, and the queued test's payload. */

beforeEach(function () {
    $this->actingAs(staff());
    config(['mail.from.address' => 'bookings@example.test']);
});

it('answers 422 on body for a document whose content isn\'t a list', function (mixed $content) {
    $this->putJson('/api/v1/admin/email-templates', ['key' => 'booking.confirmed', 'subject' => 'Confirmed {booking_time}', 'body' => ['type' => 'doc', 'content' => $content]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('body');
})->with([
    'a string' => ['oops'],
    'a number' => [5],
    'a list with a string node' => [['oops']],
]);

it('encrypts the queued test email, whose payload holds the staff member\'s address', function () {
    Mail::fake();

    $this->postJson('/api/v1/admin/email-templates/test', ['key' => 'booking.received'])->assertStatus(202);

    expect(Mail::queued(BookingEmail::class)->first())->toBeInstanceOf(ShouldBeEncrypted::class);
});
