<?php

declare(strict_types=1);

use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Support\BookingReferences;
use Pdaleramirez\LaravelBookings\Support\LocationCalendar;

/* A month's numbers grow past four digits, up to a cap that keeps every reference inside its column. */

it('numbers past 9999 with more digits', function () {
    BookingRequest::factory()->create(['reference' => 'BK-2612-9999']);

    expect(BookingReferences::next(LocationCalendar::current()))->toBe('BK-2612-10000');
});

it('fits the longest prefix and the largest number in the reference column', function () {
    expect(strlen(str_repeat('A', BookingReferences::MAX_PREFIX).'-2612-'.BookingReferences::MAX_NUMBER))
        ->toBeLessThanOrEqual(BookingReferences::COLUMN_LENGTH);
});

it('refuses to number past the cap', function () {
    BookingRequest::factory()->create(['reference' => 'BK-2612-'.BookingReferences::MAX_NUMBER]);

    expect(fn () => BookingReferences::next(LocationCalendar::current()))->toThrow(LogicException::class);
});
