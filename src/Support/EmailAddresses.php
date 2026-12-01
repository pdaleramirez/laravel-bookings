<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

/**
 * Whether an address can be emailed. A valid address may still hold a control character (a quoted local
 * part can escape a line feed); such an address is refused by the public form and treated as no address
 * wherever an email or invite would use it.
 */
final class EmailAddresses
{
    public static function hasControlCharacters(?string $email): bool
    {
        return preg_match('/[\x00-\x1F\x7F]/', (string) $email) === 1;
    }

    public static function usable(?string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false && ! self::hasControlCharacters($email);
    }
}
