<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings;

use Illuminate\Database\Eloquent\Model;
use Pdaleramirez\LaravelBookings\Contracts\OwnerContext;

/**
 * The package's configuration in one place: models, tables, columns, abilities and the owner.
 */
final class Bookings
{
    /**
     * @param  'booking_request'|'customer'|'booking'|'booking_type'|'booking_event'|'message'|'email_template'|'calendar_connection'|'user'  $key
     * @return class-string<Model>
     */
    public static function model(string $key): string
    {
        $class = config("bookings.models.{$key}");

        return $class ?? config('auth.providers.users.model');
    }

    public static function table(string $key): string
    {
        return (string) config("bookings.tables.{$key}", $key);
    }

    /** @param 'owner'|'location'|'customer'|'booking'|'booking_type'|'customer_no'|'note' $key */
    public static function column(string $key): string
    {
        return (string) config("bookings.columns.{$key}", $key);
    }

    /** @param 'view'|'act'|'delete'|'settings_view'|'settings_edit'|'integrations' $key */
    public static function ability(string $key): string
    {
        return (string) config("bookings.authorization.abilities.{$key}");
    }

    /**
     * What the owner column holds when there is no owner (the column is never null): 0, or '' when
     * `bookings.columns.owner_type` is `string`.
     */
    public static function noOwner(): int|string
    {
        return self::ownerIsString() ? '' : 0;
    }

    /** Whether owner keys are strings (such as UUIDs) rather than integers. */
    public static function ownerIsString(): bool
    {
        return config('bookings.columns.owner_type', 'integer') === 'string';
    }

    /** The current owner as stored: the owner's key, or noOwner() in a single-site app. */
    public static function ownerKey(): int|string
    {
        $key = app(OwnerContext::class)->id();

        if ($key === null) {
            return self::noOwner();
        }

        // A text column compared with a number is compared as a number in some databases ('' = 0,
        // '123e…' = 123), so string-mode keys are always strings.
        return self::ownerIsString() ? (string) $key : $key;
    }

    /** @return array<string, mixed> */
    public static function logContext(array $context = []): array
    {
        return [...app(OwnerContext::class)->logContext(), ...$context];
    }

    /** A message from the package's translations (`bookings::messages`). */
    public static function message(string $key): string
    {
        return (string) __("bookings::messages.{$key}");
    }
}
