<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support\Mail;

/** An email's subject and its HTML and plain-text bodies. */
final readonly class RenderedEmail
{
    public function __construct(
        public string $subject,
        public string $html,
        public string $text,
    ) {}
}
