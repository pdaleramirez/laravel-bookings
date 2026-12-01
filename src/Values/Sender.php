<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Values;

/** Who customer emails come from, and where replies go (address => name or null). */
final readonly class Sender
{
    /** @param array<string, ?string> $replyTo */
    public function __construct(
        public string $address,
        public ?string $name,
        public array $replyTo = [],
    ) {}
}
