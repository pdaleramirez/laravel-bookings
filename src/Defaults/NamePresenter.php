<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Defaults;

use Illuminate\Contracts\Auth\Authenticatable;
use Pdaleramirez\LaravelBookings\Contracts\UserPresenter;

/** A user as {id: the auth identifier, name: the `name` attribute}. */
final class NamePresenter implements UserPresenter
{
    public function present(?Authenticatable $user): ?array
    {
        return $user === null ? null : ['id' => $user->getAuthIdentifier(), 'name' => (string) ($user->name ?? '')];
    }
}
