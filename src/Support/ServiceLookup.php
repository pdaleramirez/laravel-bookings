<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

use Pdaleramirez\LaravelBookings\Contracts\ServiceCatalog;
use Pdaleramirez\LaravelBookings\Values\BookableService;

/**
 * The services stored requests name, looked up once per request (a list asks for all of them at once).
 */
final class ServiceLookup
{
    /** @var array<string, ?BookableService> */
    private array $found = [];

    /** @param iterable<int|string|null> $keys */
    public function preload(iterable $keys): void
    {
        $missing = [];

        foreach ($keys as $key) {
            if ($key !== null && ! array_key_exists((string) $key, $this->found)) {
                $missing[(string) $key] = $key;
            }
        }

        if ($missing === []) {
            return;
        }

        $services = app(ServiceCatalog::class)->byKeys(array_values($missing));

        foreach ($missing as $string => $key) {
            $this->found[$string] = $services[$key] ?? $services[$string] ?? null;
        }
    }

    public function find(int|string|null $key): ?BookableService
    {
        if ($key === null) {
            return null;
        }

        $this->preload([$key]);

        return $this->found[(string) $key];
    }
}
