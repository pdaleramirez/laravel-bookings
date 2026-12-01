<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

use RuntimeException;

/** A retry with nothing to do: the email isn't the latest one, or it didn't fail. */
final class NothingToRetry extends RuntimeException {}
