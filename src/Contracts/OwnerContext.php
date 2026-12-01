<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Contracts;

/**
 * The current owner (tenant) of booking data. A single-site app has none (null), stored as 0, or '' when
 * `bookings.columns.owner_type` is `string` (then every key is stored and compared as a string).
 */
interface OwnerContext
{
    public function id(): int|string|null;

    /** @return array<string, mixed> what log lines add to say whose data it is; [] for no owner */
    public function logContext(): array;
}
