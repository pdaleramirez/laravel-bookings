<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Models\Booking;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;

/** Query pieces for the bookings list, counts and export. */
final class BookingQueries
{
    /** @param Builder<BookingRequest> $query */
    public static function status(Builder $query, string $status): Builder
    {
        return match ($status) {
            BookingStatus::PENDING => $query->where('status', BookingRequest::PENDING),
            BookingStatus::DECLINED => $query->where('status', BookingRequest::DECLINED),
            BookingStatus::CONFIRMED => $query->where('status', BookingRequest::ACCEPTED)
                ->whereHas('booking', fn (Builder $q) => $q->where('status', Booking::CONFIRMED)),
            BookingStatus::CANCELLED => $query->where('status', BookingRequest::ACCEPTED)
                ->whereHas('booking', fn (Builder $q) => $q->where('status', Booking::CANCELLED)),
            default => $query,
        };
    }

    /**
     * The filters other than status: `search` (reference, name, email, or a phone by its digits), and the
     * location-local days of the request (`requested_from`, `requested_to`) and of its slot (`slot_from`,
     * `slot_to`), both inclusive.
     *
     * @param  Builder<BookingRequest>  $query
     * @param  array<string, mixed>  $filters
     */
    public static function filter(Builder $query, array $filters): Builder
    {
        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $digits = preg_replace('/\D+/', '', $search) ?? '';

            $query->where(function (Builder $q) use ($like, $digits, $search): void {
                $q->where('reference', 'like', $like)
                    ->orWhere('name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('phone', 'like', $like);

                // A phone by its digits, as typed and in the international form ("0917…" finds "+63 917…").
                foreach (array_unique([$digits, PhoneNumbers::internationalDigits($search)]) as $form) {
                    if (strlen($form) >= 2) {
                        $q->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '(', ''), ')', ''), '+', '') like ?", ["%{$form}%"]);
                    }
                }
            });
        }

        $zone = self::zone();
        [$from, $to] = [self::dayStart($filters['requested_from'] ?? null, $zone), self::dayEnd($filters['requested_to'] ?? null, $zone)];

        if ($from !== null) {
            $query->where('created_at', '>=', $from);
        }

        if ($to !== null) {
            $query->where('created_at', '<', $to);
        }

        [$slotFrom, $slotTo] = [self::dayStart($filters['slot_from'] ?? null, $zone), self::dayEnd($filters['slot_to'] ?? null, $zone)];

        if ($slotFrom !== null || $slotTo !== null) {
            $query->whereHas('booking', function (Builder $q) use ($slotFrom, $slotTo): void {
                if ($slotFrom !== null) {
                    $q->where('starts_at', '>=', $slotFrom);
                }

                if ($slotTo !== null) {
                    $q->where('starts_at', '<', $slotTo);
                }
            });
        }

        return $query;
    }

    /**
     * The list's order for a status tab: pending oldest first; confirmed soonest slot first, from today on
     * unless a slot filter is set; the others newest first.
     *
     * @param  Builder<BookingRequest>  $query
     * @param  array<string, mixed>  $filters
     */
    public static function order(Builder $query, string $status, array $filters): Builder
    {
        if ($status === BookingStatus::CONFIRMED) {
            $bookings = new (Bookings::model('booking'));
            $requests = $query->getModel();

            if (blank($filters['slot_from'] ?? null) && blank($filters['slot_to'] ?? null)) {
                $today = (LocationCalendar::current()?->today() ?? now(self::zone())->startOfDay())->utc();
                $query->whereHas('booking', fn (Builder $q) => $q->where('starts_at', '>=', $today));
            }

            return $query->orderBy(
                Bookings::model('booking')::query()->select('starts_at')
                    ->whereColumn($bookings->qualifyColumn($bookings->getKeyName()), $requests->qualifyColumn(Bookings::column('booking')))
                    ->limit(1),
            )->orderBy($requests->qualifyColumn('id'));
        }

        return $query
            ->orderBy('created_at', $status === BookingStatus::PENDING ? 'asc' : 'desc')
            ->orderBy('id', $status === BookingStatus::PENDING ? 'asc' : 'desc');
    }

    private static function zone(): string
    {
        return LocationCalendar::current()?->zone() ?? LocationCalendar::fallbackZone();
    }

    /** The UTC instant a location-local day starts. */
    private static function dayStart(mixed $date, string $zone): ?CarbonImmutable
    {
        return is_string($date) && $date !== '' ? CarbonImmutable::createFromFormat('!Y-m-d', $date, $zone)?->utc() : null;
    }

    /** The UTC instant the next local day starts: 23 or 25 hours after the start on a daylight-saving change. */
    private static function dayEnd(mixed $date, string $zone): ?CarbonImmutable
    {
        return is_string($date) && $date !== '' ? CarbonImmutable::createFromFormat('!Y-m-d', $date, $zone)?->addDay()->utc() : null;
    }
}
