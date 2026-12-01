<?php

declare(strict_types=1);

use Pdaleramirez\LaravelBookings\Support\DefaultTemplates;
use Pdaleramirez\LaravelBookings\Support\TemplatePlaceholders;

/* The default wording passes the same placeholder check as a saved template, so it never shows a raw {x}. */

it('ships default wording that uses only the placeholders each email offers', function (string $key) {
    expect(TemplatePlaceholders::unavailable($key, DefaultTemplates::subject($key)))->toBeNull()
        ->and(TemplatePlaceholders::unavailable($key, DefaultTemplates::body($key)))->toBeNull();
})->with(['booking.received', 'booking.confirmed', 'booking.declined', 'booking.rescheduled', 'booking.cancelled']);

it('keeps the host\'s names valid once aliased', function (string $key) {
    config(['bookings.templates.placeholder_aliases' => ['guest_name' => 'customer_name', 'visit_time' => 'booking_time']]);

    expect(TemplatePlaceholders::unavailable($key, DefaultTemplates::subject($key)))->toBeNull()
        ->and(TemplatePlaceholders::unavailable($key, DefaultTemplates::body($key)))->toBeNull();
})->with(['booking.received', 'booking.confirmed', 'booking.declined', 'booking.rescheduled', 'booking.cancelled']);

it('names the first placeholder an email doesn\'t offer', function () {
    expect(TemplatePlaceholders::unavailable('booking.declined', 'About {booking_time} and {nope}'))->toBe('{booking_time}')
        ->and(TemplatePlaceholders::unavailable('booking.confirmed', ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Moved from {previous_booking_time}']]]]]))->toBe('{previous_booking_time}');
});
