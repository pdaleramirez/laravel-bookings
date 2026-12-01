<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Values;

/**
 * A service a visitor may ask for: `key` is what requests store, `publicId` what the API shows.
 */
final readonly class BookableService
{
    public function __construct(
        public int|string $key,
        public string $publicId,
        public string $name,
        public ?int $durationMinutes = null,
    ) {}
}
