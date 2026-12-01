<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

use InvalidArgumentException;

/**
 * The status rules: pending → confirmed | declined; confirmed → confirmed (reschedule) | cancelled.
 * Declined and cancelled are final. Pure, so the API, jobs and tests share one table.
 */
final class BookingTransitions
{
    /** action => [allowed current statuses, resulting status] */
    private const TRANSITIONS = [
        'accept' => [[BookingStatus::PENDING], BookingStatus::CONFIRMED],
        'decline' => [[BookingStatus::PENDING], BookingStatus::DECLINED],
        'reschedule' => [[BookingStatus::CONFIRMED], BookingStatus::CONFIRMED],
        'cancel' => [[BookingStatus::CONFIRMED], BookingStatus::CANCELLED],
    ];

    /** The status $action produces from $current; throws when unknown or not allowed. */
    public static function next(string $action, string $current): string
    {
        [$from, $to] = self::TRANSITIONS[$action] ?? throw new InvalidArgumentException('Unknown booking action.');

        if (! in_array($current, $from, true)) {
            throw new InvalidArgumentException("A {$current} booking does not allow {$action}.");
        }

        return $to;
    }

    /** @return list<string> the actions a booking in $current allows, in the table's order */
    public static function actions(string $current): array
    {
        return array_keys(array_filter(self::TRANSITIONS, fn (array $rule) => in_array($current, $rule[0], true)));
    }

    public static function allows(string $action, string $current): bool
    {
        return in_array($action, self::actions($current), true);
    }
}
