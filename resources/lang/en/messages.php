<?php

declare(strict_types=1);

/*
 * Every message the API shows. Override any of them in lang/vendor/bookings/{locale}/messages.php.
 */
return [
    // The public request
    'payload_too_large' => 'This request is too large.',
    'unsupported_media_type' => 'Send the request as JSON.',
    'no_location' => 'Requests can\'t be sent right now. Please try again later.',
    'unavailable' => 'Requests can\'t be sent right now. Please try again later.',
    'rate_limited' => 'Too many requests. Please try again later.',
    'turnstile_failed' => 'We couldn\'t confirm you\'re not a robot. Please try again.',
    'name' => 'Please enter your name.',
    'email' => 'Please enter a valid email address.',
    'date_past' => 'Please choose today or a later date.',
    'date_far' => 'Please choose a date closer to today.',
    'date_closed' => 'We\'re closed on that day. Please pick another.',
    'time' => 'Please choose a time from the list.',
    'phone' => 'Please check the contact number.',
    'consent' => 'Please tick the box to agree.',
    'service' => 'Please choose a service from the list.',

    // Staff
    'length' => 'Choose a length between 5 minutes and 8 hours.',
    'customer' => 'Choose a customer from the list, or a new customer.',
    'time_past' => 'That time is in the past.',
    'same_time' => 'Choose a different time.',
    'reason' => 'Give a short reason. Staff see it; the customer doesn\'t.',
    'template_key' => 'Choose one of the customer emails.',
    'placeholder' => ':name isn\'t available in this email.',
    'no_email' => 'Your account has no email address to send the test to.',
    'rich_text_invalid' => 'Use paragraphs, headings 2–4, bold, italic, links and lists only.',
    'rich_text_empty' => 'Write some text.',
    'status_pending' => 'This booking is still pending.',
    'status_confirmed' => 'This booking is already confirmed.',
    'status_declined' => 'This booking was declined.',
    'status_cancelled' => 'This booking was cancelled.',
    'queued' => 'Queued. It runs in a moment.',
    'nothing_to_retry' => 'There is nothing to retry.',
    'google_not_configured' => 'Google Calendar isn\'t set up on this server.',
    'not_implemented' => 'Not implemented yet',
];
