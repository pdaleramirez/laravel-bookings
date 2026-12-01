<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Contracts\OwnerContext;

/**
 * Rows belong to the current owner (OwnerContext): filled on insert, and every query filtered by it
 * unless `bookings.scope_by_owner` is off (a host whose models scope themselves). The fill is a
 * `creating` listener, so saveQuietly() and createQuietly() skip it: set the owner column yourself then.
 */
trait HasOwner
{
    public static function bootHasOwner(): void
    {
        static::creating(function (Model $model): void {
            $column = Bookings::column('owner');

            if ($model->getAttribute($column) !== null) {
                return;
            }

            // With no owner, a host that scopes its own models decides (it may refuse the write); only
            // the package's own scoping stores the no-owner sentinel.
            if (app(OwnerContext::class)->id() === null && ! config('bookings.scope_by_owner', true)) {
                return;
            }

            $model->setAttribute($column, Bookings::ownerKey());
        });

        static::addGlobalScope('bookings.owner', function (Builder $query): void {
            if (config('bookings.scope_by_owner', true)) {
                $query->where($query->qualifyColumn(Bookings::column('owner')), Bookings::ownerKey());
            }
        });
    }
}
