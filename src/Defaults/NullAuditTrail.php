<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Defaults;

use Illuminate\Database\Eloquent\Model;
use Pdaleramirez\LaravelBookings\Contracts\AuditTrail;

/** Records nothing. Bind your own AuditTrail to keep an activity log. */
final class NullAuditTrail implements AuditTrail
{
    public function record(string $event, ?Model $subject, array $properties = [], bool $recordClient = true): void {}
}
