<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Defaults;

use Pdaleramirez\LaravelBookings\Contracts\SenderIdentity;
use Pdaleramirez\LaravelBookings\Contracts\Settings;
use Pdaleramirez\LaravelBookings\Support\EmailAddresses;
use Pdaleramirez\LaravelBookings\Values\Location;
use Pdaleramirez\LaravelBookings\Values\Sender;

/**
 * From the app's `mail.from.address`, named `booking.sender_name` (else `mail.from.name`). Replies go to
 * `booking.reply_to`, else `booking.notification_emails`, else the location's email.
 */
final class SettingsSenderIdentity implements SenderIdentity
{
    public function __construct(private readonly Settings $settings) {}

    public function for(?Location $location): Sender
    {
        $name = $this->settings->get('booking.sender_name', $location);
        $replyTo = self::emails($this->settings->get('booking.reply_to', $location))
            ?: self::emails($this->settings->get('booking.notification_emails', $location))
            ?: self::emails([$location?->email]);

        return new Sender(
            (string) config('mail.from.address'),
            filled($name) ? (string) $name : config('mail.from.name'),
            array_fill_keys($replyTo, null),
        );
    }

    /** @return list<string> the valid addresses in $value */
    public static function emails(mixed $value): array
    {
        return array_values(array_unique(array_filter(
            array_map(fn ($email) => is_string($email) ? trim($email) : '', (array) $value),
            fn (string $email) => EmailAddresses::usable($email),
        )));
    }
}
