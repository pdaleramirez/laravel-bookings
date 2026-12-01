<?php

declare(strict_types=1);

use Pdaleramirez\LaravelBookings\Support\DefaultTemplates;
use Pdaleramirez\LaravelBookings\Support\Placeholders;

/* A host's own names for the email placeholders (`bookings.templates.placeholder_aliases`, alias => name). */

const HOST_ALIASES = [
    'guest_name' => 'customer_name',
    'venue_name' => 'location_name',
    'venue_address' => 'location_address',
    'venue_phone' => 'location_phone',
    'visit_time' => 'booking_time',
    'previous_visit_time' => 'previous_booking_time',
];

it('lists the package\'s names when the host has no aliases', function () {
    expect(DefaultTemplates::placeholders('booking.rescheduled'))
        ->toBe(['customer_name', 'service', 'reference', 'location_name', 'location_address', 'location_phone', 'sender_name', 'booking_time', 'previous_booking_time']);
});

it('lists the host\'s names and writes the default wording with them', function () {
    config(['bookings.templates.placeholder_aliases' => HOST_ALIASES]);

    expect(DefaultTemplates::placeholders('booking.rescheduled'))
        ->toBe(['guest_name', 'service', 'reference', 'venue_name', 'venue_address', 'venue_phone', 'sender_name', 'visit_time', 'previous_visit_time'])
        ->and(DefaultTemplates::subject('booking.confirmed'))->toContain('{visit_time}')->not->toContain('{booking_time}')
        ->and(json_encode(DefaultTemplates::body('booking.rescheduled')))->toContain('{guest_name}')->toContain('{previous_visit_time}')->not->toContain('{customer_name}');
});

it('fills a placeholder by its name or the host\'s alias, and leaves unknown ones', function () {
    config(['bookings.templates.placeholder_aliases' => HOST_ALIASES]);

    $text = Placeholders::fill('Hi {guest_name} ({customer_name}), see you {visit_time} / {booking_time}. {unknown}', [
        'customer_name' => 'Test Customer',
        'booking_time' => 'Tuesday 9:30 AM',
    ]);

    expect($text)->toBe('Hi Test Customer (Test Customer), see you Tuesday 9:30 AM / Tuesday 9:30 AM. {unknown}');
});

it('fills the package\'s names when the host has no aliases', function () {
    expect(Placeholders::fill('Hi {customer_name}, {guest_name}.', ['customer_name' => 'Test Customer']))
        ->toBe('Hi Test Customer, {guest_name}.');
});

it('shows the host\'s names in the templates API', function () {
    config(['bookings.templates.placeholder_aliases' => HOST_ALIASES]);

    $this->actingAs(staff())->getJson('/api/v1/admin/email-templates')
        ->assertOk()
        ->assertJsonPath('data.1.placeholders', ['guest_name', 'service', 'reference', 'venue_name', 'venue_address', 'venue_phone', 'sender_name', 'visit_time']);
});
