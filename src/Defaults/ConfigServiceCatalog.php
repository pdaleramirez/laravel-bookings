<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Defaults;

use Pdaleramirez\LaravelBookings\Contracts\ServiceCatalog;
use Pdaleramirez\LaravelBookings\Values\BookableService;

/** The services in `bookings.services` ({id, name, duration_minutes}); the id is stored and shown. */
final class ConfigServiceCatalog implements ServiceCatalog
{
    public function bookable(string $publicId): ?BookableService
    {
        return $this->all()[$publicId] ?? null;
    }

    public function byKeys(array $keys): array
    {
        return array_intersect_key($this->all(), array_flip(array_map('strval', $keys)));
    }

    /** @return array<string, BookableService> */
    private function all(): array
    {
        $services = [];

        foreach ((array) config('bookings.services', []) as $service) {
            if (is_array($service) && isset($service['id'], $service['name'])) {
                $id = (string) $service['id'];
                $services[$id] = new BookableService($id, $id, (string) $service['name'], isset($service['duration_minutes']) ? (int) $service['duration_minutes'] : null);
            }
        }

        return $services;
    }
}
