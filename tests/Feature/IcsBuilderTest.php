<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Pdaleramirez\LaravelBookings\Ics\IcsBuilder;
use Pdaleramirez\LaravelBookings\Ics\Invite;

/* The calendar invite (RFC 5545) attached to the confirmed, rescheduled and cancelled emails. */

function testInvite(array $overrides = []): Invite
{
    return new Invite(...[
        'method' => 'REQUEST',
        'uid' => 'booking-01jeb2c3d4e5f6g7h8j9k0m1n2@example.test',
        'sequence' => 0,
        'start' => CarbonImmutable::parse('2026-12-08 01:30:00', 'UTC'),
        'end' => CarbonImmutable::parse('2026-12-08 02:30:00', 'UTC'),
        'summary' => 'Cleaning at Test Location',
        'location' => 'Test Location, 1 Example Street; Suite 2',
        'organizerEmail' => 'desk@example.test',
        'organizerName' => 'Test Location Team',
        'attendeeEmail' => 'customer@example.test',
        'attendeeName' => 'Test Customer',
        ...$overrides,
    ]);
}

/** @return list<string> the unfolded lines */
function unfolded(string $ics): array
{
    return explode("\r\n", rtrim(str_replace("\r\n ", '', $ics), "\r\n"));
}

it('writes a request with every property, in UTC, with CRLF line ends', function () {
    $ics = app(IcsBuilder::class)->build(testInvite());
    $lines = unfolded($ics);

    expect($ics)->toEndWith("\r\n")
        ->and(str_replace("\r\n", '', $ics))->not->toContain("\n")
        ->and($lines[0])->toBe('BEGIN:VCALENDAR')
        ->and($lines)->toContain(
            'VERSION:2.0',
            'PRODID:-//Laravel Bookings//EN',
            'METHOD:REQUEST',
            'BEGIN:VEVENT',
            'UID:booking-01jeb2c3d4e5f6g7h8j9k0m1n2@example.test',
            'SEQUENCE:0',
            'DTSTAMP:20261207T020000Z',
            'DTSTART:20261208T013000Z',
            'DTEND:20261208T023000Z',
            'SUMMARY:Cleaning at Test Location',
            'LOCATION:Test Location\, 1 Example Street\; Suite 2',
            'STATUS:CONFIRMED',
            'ORGANIZER;CN=Test Location Team:mailto:desk@example.test',
            'ATTENDEE;CN=Test Customer;PARTSTAT=ACCEPTED;RSVP=FALSE:mailto:customer@example.test',
            'END:VEVENT',
        )
        ->and(end($lines))->toBe('END:VCALENDAR');
});

it('writes a cancellation with STATUS:CANCELLED', function () {
    $lines = unfolded(app(IcsBuilder::class)->build(testInvite(['method' => 'CANCEL', 'sequence' => 2])));

    expect($lines)->toContain('METHOD:CANCEL', 'STATUS:CANCELLED', 'SEQUENCE:2')
        ->not->toContain('STATUS:CONFIRMED');
});

it('escapes backslashes and new lines in text, and quotes a name with a separator', function () {
    $lines = unfolded(app(IcsBuilder::class)->build(testInvite([
        'summary' => "Back\\slash at Test\nLocation",
        'attendeeName' => 'Customer, Test',
    ])));

    expect($lines)->toContain('SUMMARY:Back\\\\slash at Test\\nLocation')
        ->toContain('ATTENDEE;CN="Customer, Test";PARTSTAT=ACCEPTED;RSVP=FALSE:mailto:customer@example.test');
});

it('folds lines at 75 octets without splitting a character, and they unfold to the original', function () {
    $name = str_repeat('Ñame ', 24);
    $ics = app(IcsBuilder::class)->build(testInvite(['summary' => $name]));

    foreach (explode("\r\n", $ics) as $line) {
        expect(strlen($line))->toBeLessThanOrEqual(75)
            ->and(mb_check_encoding($line, 'UTF-8'))->toBeTrue();
    }

    expect(unfolded($ics))->toContain('SUMMARY:'.$name);
});
