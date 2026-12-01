<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

use RuntimeException;

/**
 * A request couldn't be stored after its retries. Carries no previous exception: a database error's
 * message holds the SQL bindings, which are the visitor's personal data, and must never reach a log.
 */
final class IntakeUnavailable extends RuntimeException {}
