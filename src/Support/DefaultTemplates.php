<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

/**
 * The customer emails' default wording and placeholders. A key without a saved template uses these;
 * `bookings.templates.defaults.{key}` changes the label, subject or paragraphs, and
 * `bookings.templates.placeholder_aliases` gives the placeholders the host's names.
 */
final class DefaultTemplates
{
    private const COMMON = ['customer_name', 'service', 'reference', 'location_name', 'location_address', 'location_phone', 'sender_name'];

    private const SIGN_OFF = ['If you have questions, reply to this email.', '{sender_name}'];

    /** @return array<string, array{label: string, subject: string, paragraphs: list<string>, extra: list<string>}> */
    private static function definitions(): array
    {
        $definitions = [
            'booking.received' => [
                'label' => 'Request received',
                'subject' => 'We\'ve received your booking request ({reference})',
                'paragraphs' => ['Hi {customer_name},', 'Thank you for requesting {service}. Your preferred time: {preferred_schedule}.', 'This isn\'t a confirmed booking yet: we\'ll email you as soon as we confirm a time.', ...self::SIGN_OFF],
                'extra' => ['preferred_schedule'],
            ],
            'booking.confirmed' => [
                'label' => 'Booking confirmed',
                'subject' => 'Your booking is confirmed – {booking_time}',
                'paragraphs' => ['Hi {customer_name},', 'Your booking for {service} is confirmed for {booking_time}.', ...self::SIGN_OFF],
                'extra' => ['booking_time'],
            ],
            'booking.declined' => [
                'label' => 'Request declined',
                'subject' => 'About your booking request',
                'paragraphs' => ['Hi {customer_name},', 'Thank you for requesting {service}. Unfortunately we can\'t accommodate this request.', 'You are welcome to request another time.', ...self::SIGN_OFF],
                'extra' => ['preferred_schedule'],
            ],
            'booking.rescheduled' => [
                'label' => 'Booking rescheduled',
                'subject' => 'Your booking has moved – {booking_time}',
                'paragraphs' => ['Hi {customer_name},', 'Your booking for {service} has moved from {previous_booking_time} to {booking_time}.', ...self::SIGN_OFF],
                'extra' => ['booking_time', 'previous_booking_time'],
            ],
            'booking.cancelled' => [
                'label' => 'Booking cancelled',
                'subject' => 'Your booking has been cancelled',
                'paragraphs' => ['Hi {customer_name},', 'Your booking for {service} on {booking_time} has been cancelled.', ...self::SIGN_OFF],
                'extra' => ['booking_time'],
            ],
        ];

        foreach ((array) config('bookings.templates.defaults', []) as $key => $changes) {
            if (isset($definitions[$key]) && is_array($changes)) {
                $definitions[$key] = [...$definitions[$key], ...array_intersect_key($changes, array_flip(['label', 'subject', 'paragraphs']))];
            }
        }

        return $definitions;
    }

    /** @return list<string> the editable keys, in display order */
    public static function keys(): array
    {
        return array_keys(self::definitions());
    }

    public static function label(string $key): string
    {
        return self::definitions()[$key]['label'];
    }

    /** The default subject, with the host's placeholder names. */
    public static function subject(string $key): string
    {
        return Placeholders::toShown(self::definitions()[$key]['subject']);
    }

    /** @return array<string, mixed> the default body as a Tiptap document */
    public static function body(string $key): array
    {
        return ['type' => 'doc', 'content' => array_map(
            fn (string $text) => ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => Placeholders::toShown($text)]]],
            self::definitions()[$key]['paragraphs'],
        )];
    }

    /** @return list<string> the placeholders $key may use, by the names staff see */
    public static function placeholders(string $key): array
    {
        return array_map(Placeholders::shown(...), [...self::COMMON, ...self::definitions()[$key]['extra']]);
    }
}
