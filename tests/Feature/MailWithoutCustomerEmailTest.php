<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Mail;
use Pdaleramirez\LaravelBookings\Models\BookingEvent;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Models\Message;
use Pdaleramirez\LaravelBookings\Support\LocationCalendar;
use Pdaleramirez\LaravelBookings\Support\Mail\BookingMailer;

/* A request with no customer address (one a host creates itself) emails only the location, and its history row stays 'none'. */

it('emails no customer without an address and leaves the history row at none', function () {
    Mail::fake();
    bookingSetting('booking.notification_emails', ['desk@example.test']);
    $request = BookingRequest::factory()->create(['email' => '']);
    $event = BookingEvent::factory()->for($request, 'bookingRequest')->create(['email_status' => 'none']);

    app(BookingMailer::class)->requested($request, LocationCalendar::current(), $event, 'http://localhost/admin/bookings/'.$request->ulid);

    expect($event->fresh()->email_status)->toBe('none')
        ->and($event->fresh()->emailed_at)->toBeNull()
        ->and(Message::query()->pluck('template_key')->all())->toBe(['booking.notification']);
});
