<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Calendar\Google;

use RuntimeException;

/**
 * A Google call that failed. The message is only a code (auth_revoked, not_found, rate_limited, server_error,
 * network), never Google's text, so it can reach the log and `failed_jobs`.
 */
final class GoogleSyncFailed extends RuntimeException
{
    public const AUTH_REVOKED = 'auth_revoked';

    public const NOT_FOUND = 'not_found';

    public const RATE_LIMITED = 'rate_limited';

    public const SERVER_ERROR = 'server_error';

    public const NETWORK = 'network';

    /** An event with the id already exists (handled by the sync, never stored). */
    public const CONFLICT = 'conflict';

    public function code(): string
    {
        return $this->getMessage();
    }
}
