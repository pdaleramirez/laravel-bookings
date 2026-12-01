<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Pdaleramirez\LaravelBookings\Contracts\Locations;
use Pdaleramirez\LaravelBookings\Contracts\Settings;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Values\Location;

/**
 * A location and its local calendar: today, opening days, local times as UTC instants, and the times
 * visitors may pick.
 */
final class LocationCalendar
{
    private const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    public function __construct(public readonly Location $location) {}

    /** The location new requests go to, or null when none takes requests. */
    public static function current(): ?self
    {
        $location = app(Locations::class)->current();

        return $location === null ? null : new self($location);
    }

    /** The location a request was made at; one that no longer exists keeps only its key and the app's zone. */
    public static function of(BookingRequest $request): self
    {
        $key = $request->locationKey();
        $location = $key === null ? null : app(Locations::class)->find($key);

        return new self($location ?? new Location($key ?? 0, '', self::fallbackZone()));
    }

    /** The zone used when no location is known. */
    public static function fallbackZone(): string
    {
        return (string) (config('bookings.fallback_timezone') ?: config('app.timezone', 'UTC'));
    }

    public function zone(): string
    {
        return $this->location->timezone ?: self::fallbackZone();
    }

    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now($this->zone())->startOfDay();
    }

    /** Whether the location opens on $date (YYYY-MM-DD). Unknown hours never close a day. */
    public function isOpenOn(string $date): bool
    {
        $hours = $this->location->hours;

        if ($hours === []) {
            return true;
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone($this->zone()));

        if ($parsed === false) {
            return false;
        }

        $day = self::DAYS[(int) $parsed->format('N') - 1];

        foreach ($hours as $row) {
            if (($row['day'] ?? null) === $day && empty($row['closed']) && is_string($row['open'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /** The local date and time as a UTC instant, or null when they don't parse. */
    public function instant(string $date, string $time): ?CarbonImmutable
    {
        $local = DateTimeImmutable::createFromFormat('!Y-m-d H:i', "{$date} {$time}", new DateTimeZone($this->zone()));

        return $local === false || $local->format('Y-m-d H:i') !== "{$date} {$time}" ? null : CarbonImmutable::instance($local)->utc();
    }

    /** @return list<string> the times visitors may pick, as "HH:MM" */
    public function timeOptions(): array
    {
        return array_values(array_map(fn ($time) => substr((string) $time, 0, 5), (array) app(Settings::class)->get('booking.time_options', $this->location)));
    }

    /** "2:00 PM" or "14:00" → "14:00"; null when it is neither. */
    public static function clock(string $value): ?string
    {
        $value = strtoupper(trim($value));

        foreach (['!g:i A', '!H:i'] as $format) {
            $time = DateTimeImmutable::createFromFormat($format, $value);

            if ($time !== false && $time->format(substr($format, 1)) === $value) {
                return $time->format('H:i');
            }
        }

        return null;
    }
}
