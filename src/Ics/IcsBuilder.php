<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Ics;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Writes an invite as an iCalendar file (RFC 5545): CRLF line ends, times in UTC, text escaped, and lines
 * folded at 75 octets without splitting a character.
 */
final class IcsBuilder
{
    private const OCTETS = 75;

    public function build(Invite $invite): string
    {
        $cancel = $invite->method === Invite::CANCEL;

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:'.(string) config('bookings.ics.product_id', '-//Laravel Bookings//EN'),
            'CALSCALE:GREGORIAN',
            'METHOD:'.($cancel ? Invite::CANCEL : Invite::REQUEST),
            'BEGIN:VEVENT',
            'UID:'.$invite->uid,
            'SEQUENCE:'.$invite->sequence,
            'DTSTAMP:'.self::utc(CarbonImmutable::now()),
            'DTSTART:'.self::utc($invite->start),
            'DTEND:'.self::utc($invite->end),
            'SUMMARY:'.self::text($invite->summary),
            'LOCATION:'.self::text($invite->location),
            'STATUS:'.($cancel ? 'CANCELLED' : 'CONFIRMED'),
            'ORGANIZER'.self::name($invite->organizerName).':mailto:'.self::email($invite->organizerEmail),
            'ATTENDEE'.self::name($invite->attendeeName).';PARTSTAT=ACCEPTED;RSVP=FALSE:mailto:'.self::email($invite->attendeeEmail),
            'END:VEVENT',
            'END:VCALENDAR',
        ];

        return implode('', array_map(fn (string $line) => self::fold($line)."\r\n", $lines));
    }

    private static function utc(CarbonImmutable $time): string
    {
        return $time->utc()->format('Ymd\THis\Z');
    }

    /**
     * An address for `mailto:`. A valid address may still hold a control character (a quoted local part can
     * escape a line feed), which would end the property and inject others: refused.
     */
    private static function email(string $email): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $email) === 1) {
            throw new InvalidArgumentException('An invite\'s email address can\'t contain control characters.');
        }

        return $email;
    }

    /** Control characters other than tab, carriage return and line feed, dropped from text and names. */
    private static function printable(string $value): string
    {
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
    }

    /** A TEXT value: control characters dropped (tabs kept); backslash, semicolon, comma and new lines escaped. */
    private static function text(string $value): string
    {
        $value = self::printable($value);

        return str_replace(['\\', ';', ',', "\r\n", "\n", "\r"], ['\\\\', '\;', '\,', '\n', '\n', '\n'], $value);
    }

    /** The CN parameter, quoted when it holds a separator; double quotes can't appear in it. */
    private static function name(?string $name): string
    {
        $name = trim(self::printable(str_replace(['"', "\r", "\n"], ['', ' ', ' '], (string) $name)));

        if ($name === '') {
            return '';
        }

        return ';CN='.(preg_match('/[:;,]/', $name) === 1 ? '"'.$name.'"' : $name);
    }

    /** Lines of at most 75 octets; a continuation starts with a space. */
    private static function fold(string $line): string
    {
        if (strlen($line) <= self::OCTETS) {
            return $line;
        }

        $out = [];
        $current = '';

        foreach (mb_str_split($line) as $character) {
            if (strlen($current) + strlen($character) > self::OCTETS) {
                $out[] = $current;
                $current = ' ';
            }

            $current .= $character;
        }

        $out[] = $current;

        return implode("\r\n", $out);
    }
}
