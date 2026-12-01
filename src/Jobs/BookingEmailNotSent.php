<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Jobs;

use RuntimeException;
use Throwable;

/**
 * A booking email the transport refused, for the queue to try again. Its message is only the original
 * exception's class, with no previous exception: transport messages often hold the recipients'
 * addresses, and this one reaches the log and `failed_jobs`.
 */
final class BookingEmailNotSent extends RuntimeException
{
    public static function from(Throwable $e): self
    {
        return new self($e::class);
    }

    /** The class of the exception that stopped the send. */
    public function cause(): string
    {
        return $this->getMessage();
    }
}
