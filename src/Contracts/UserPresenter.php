<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * How staff appear in the API (history, template and calendar authors).
 */
interface UserPresenter
{
    /** @return array{id: int|string, name: string}|null */
    public function present(?Authenticatable $user): ?array;
}
