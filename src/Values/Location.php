<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Values;

/**
 * A place bookings happen. `hours` is a list of {day: mon…sun, open, close, closed}; empty means
 * every day is open.
 */
final readonly class Location
{
    /** @param list<array<string, mixed>> $hours */
    public function __construct(
        public int|string $id,
        public string $name,
        public string $timezone,
        public ?string $address = null,
        public ?string $phone = null,
        public ?string $email = null,
        public array $hours = [],
    ) {}
}
