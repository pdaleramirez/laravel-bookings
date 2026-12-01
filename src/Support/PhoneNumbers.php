<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

/** Phone numbers in E.164 (`+` and 8–15 digits), for matching customers. */
final class PhoneNumbers
{
    /**
     * "+63 917 123 4567" → "+639171234567". A national number starting with 0 is read through
     * `bookings.customers.phone_country_code`; without one, or for anything else, null.
     */
    public static function e164(?string $phone): ?string
    {
        $phone = trim((string) $phone);
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        $country = preg_replace('/\D+/', '', (string) config('bookings.customers.phone_country_code')) ?? '';

        $number = match (true) {
            str_starts_with($phone, '+') => $digits,
            str_starts_with($phone, '00') => substr($digits, 2),
            $country !== '' && str_starts_with($digits, '0') => $country.substr($digits, 1),
            default => '',
        };

        return preg_match('/^[1-9]\d{7,14}$/', $number) === 1 ? '+'.$number : null;
    }

    /**
     * The digits of a (partial) number as typed, in the international form stored numbers start with:
     * "0917 123" → "63917123" with country code 63; "+63 917" → "63917"; otherwise the digits as typed.
     */
    public static function internationalDigits(string $typed): string
    {
        $typed = trim($typed);
        $digits = preg_replace('/\D+/', '', $typed) ?? '';
        $country = preg_replace('/\D+/', '', (string) config('bookings.customers.phone_country_code')) ?? '';

        return match (true) {
            str_starts_with($typed, '+') => $digits,
            str_starts_with($digits, '00') => substr($digits, 2),
            $country !== '' && str_starts_with($digits, '0') => $country.substr($digits, 1),
            default => $digits,
        };
    }
}
