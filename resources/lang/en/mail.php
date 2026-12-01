<?php

declare(strict_types=1);

/*
 * The emails' fixed wording. Override any of it in lang/vendor/bookings/{locale}/mail.php.
 */
return [
    'note_heading' => 'A note for you:',
    'next_available' => 'Next available date',

    // To the location's inboxes when a request comes in (not editable as a template).
    'notification' => [
        'subject' => 'New booking request :reference: :service',
        'heading' => 'A new booking request from the website',
        'name' => 'Name: :value',
        'email' => 'Email: :value',
        'phone' => 'Contact number: :value',
        'not_provided' => 'Not provided',
        'service' => 'Service: :value',
        'date' => 'Preferred date: :value',
        'time' => 'Preferred time: :value',
        'reference' => 'Reference: :value',
        'consent' => 'The visitor agreed to have these details stored and to be contacted about this request.',
        'not_confirmed' => 'This isn\'t a confirmed booking yet. Accept, decline or reschedule it here:',
    ],
    // The calendar invite's title.
    'ics_summary' => ':service at :location',
    // The Google Calendar event (no notes, reasons or attendees).
    'google' => [
        'summary' => ':service – :name',
        'service' => 'Service: :value',
        'name' => 'Name: :value',
        'email' => 'Email: :value',
        'phone' => 'Phone: :value',
    ],
];
