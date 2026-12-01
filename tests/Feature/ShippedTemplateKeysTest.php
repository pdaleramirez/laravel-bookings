<?php

declare(strict_types=1);

use Pdaleramirez\LaravelBookings\Support\DefaultTemplates;

/*
 * ShippedTemplatesTest lists the editable keys by hand (its datasets are built before the app boots). This keeps
 * that list honest: a key added later fails here until the list there is updated. The location's notification
 * is fixed text from translations, not an editable template, so it isn't one of them.
 */

it('has exactly the editable keys ShippedTemplatesTest lists', function () {
    expect(DefaultTemplates::keys())->toBe(['booking.received', 'booking.confirmed', 'booking.declined', 'booking.rescheduled', 'booking.cancelled'])
        ->not->toContain((string) config('bookings.mail.notification_key'));
});
