<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Pdaleramirez\LaravelBookings\Contracts\AuditTrail;

final class RecordingAuditTrail implements AuditTrail
{
    /** @var list<array{event: string, subject: ?Model, properties: array<string, mixed>, recordClient: bool}> */
    public array $entries = [];

    public function record(string $event, ?Model $subject, array $properties = [], bool $recordClient = true): void
    {
        $this->entries[] = compact('event', 'subject', 'properties', 'recordClient');
    }
}
