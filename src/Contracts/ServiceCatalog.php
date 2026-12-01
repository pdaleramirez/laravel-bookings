<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Contracts;

use Pdaleramirez\LaravelBookings\Values\BookableService;

/**
 * The services a visitor may ask for.
 */
interface ServiceCatalog
{
    /** A service a visitor may pick now, by the id the website sends; null when not bookable. */
    public function bookable(string $publicId): ?BookableService;

    /**
     * Services by their stored keys, bookable or not (old requests still show theirs).
     *
     * @param  list<int|string>  $keys
     * @return array<int|string, BookableService> keyed by stored key
     */
    public function byKeys(array $keys): array;
}
