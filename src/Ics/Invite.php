<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Ics;

use Carbon\CarbonImmutable;

/** What one calendar invite says. `method` is REQUEST (add or move) or CANCEL (remove). */
final readonly class Invite
{
    public const REQUEST = 'REQUEST';

    public const CANCEL = 'CANCEL';

    public function __construct(
        public string $method,
        public string $uid,
        public int $sequence,
        public CarbonImmutable $start,
        public CarbonImmutable $end,
        public string $summary,
        public string $location,
        public string $organizerEmail,
        public ?string $organizerName,
        public string $attendeeEmail,
        public ?string $attendeeName,
    ) {}
}
