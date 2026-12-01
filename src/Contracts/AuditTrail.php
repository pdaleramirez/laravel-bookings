<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Contracts;

use Illuminate\Database\Eloquent\Model;

/**
 * Where the package records what happened (booking.requested, …).
 */
interface AuditTrail
{
    /**
     * @param  array<string, mixed>  $properties  never personal data
     * @param  bool  $recordClient  false: keep no IP address or user agent (a visitor's request)
     */
    public function record(string $event, ?Model $subject, array $properties = [], bool $recordClient = true): void;
}
