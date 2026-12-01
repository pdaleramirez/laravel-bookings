<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Http\Resources;

use Illuminate\Http\Request;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Contracts\CustomerResolver;
use Pdaleramirez\LaravelBookings\Contracts\Settings;
use Pdaleramirez\LaravelBookings\Contracts\UserPresenter;
use Pdaleramirez\LaravelBookings\Models\BookingEvent;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Support\BookingStatus;
use Pdaleramirez\LaravelBookings\Support\BookingTransitions;
use Pdaleramirez\LaravelBookings\Support\LocationBookings;
use Pdaleramirez\LaravelBookings\Support\LocationCalendar;
use Pdaleramirez\LaravelBookings\Support\ServiceLookup;

/**
 * One request for the booking page. Load `customer` and `events.user` too. `customer_candidates` is
 * filled while the request is pending.
 *
 * @mixin BookingRequest
 */
final class BookingResource extends BookingListResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var BookingRequest $booking */
        $booking = $this->resource;
        $status = BookingStatus::of($booking);
        $calendar = LocationCalendar::of($booking);
        $user = $request->user();
        $acts = (bool) $user?->can(Bookings::ability('act'));
        $presenter = app(UserPresenter::class);
        $customer = $booking->customer;

        return [
            ...parent::toArray($request),
            'consent' => ['text' => $booking->consent_text, 'at' => $booking->consented_at?->toIso8601ZuluString()],
            'spam_check' => $booking->spam_check,
            'location' => ['id' => $calendar->location->id, 'name' => $calendar->location->name === '' ? null : $calendar->location->name],
            'customer' => $customer === null ? null : [
                'id' => $customer->ulid,
                'customer_no' => $customer->number(),
                'name' => $customer->fullName(),
            ],
            'customer_candidates' => $status === BookingStatus::PENDING ? $this->candidates($booking) : [],
            'suggested' => $this->suggested($booking, $calendar),
            'decline_reason' => $booking->decline_reason,
            'cancel_reason' => $booking->booking?->cancel_reason,
            'history' => $booking->events->sortByDesc('id')->values()->map(fn (BookingEvent $event) => [
                'id' => $event->id,
                'action' => $event->action,
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'old_starts_at' => $event->old_starts_at?->toIso8601ZuluString(),
                'new_starts_at' => $event->new_starts_at?->toIso8601ZuluString(),
                'note_to_customer' => $event->note(),
                'email_status' => $event->email_status,
                'emailed_at' => $event->emailed_at?->toIso8601ZuluString(),
                'user' => $presenter->present($event->user),
                'created_at' => $event->created_at?->toIso8601ZuluString(),
            ])->all(),
            'same_day' => $this->sameDay($booking, $status, $calendar),
            'can' => [
                'accept' => $acts && BookingTransitions::allows('accept', $status),
                'decline' => $acts && BookingTransitions::allows('decline', $status),
                'reschedule' => $acts && $booking->booking !== null && BookingTransitions::allows('reschedule', $status),
                'cancel' => $acts && $booking->booking !== null && BookingTransitions::allows('cancel', $status),
                'delete' => (bool) $user?->can(Bookings::ability('delete')),
                'retry_calendar' => $acts && $booking->booking?->google_sync_status === 'failed',
                'retry_email' => $acts && $booking->latestEvent?->email_status === 'failed',
            ],
        ];
    }

    /** @return list<array<string, ?string>> customers this request may belong to, best match first */
    private function candidates(BookingRequest $booking): array
    {
        return array_map(fn (array $match) => [
            'id' => $match['customer']->ulid,
            'customer_no' => $match['customer']->number(),
            'name' => $match['customer']->fullName(),
            'email' => $match['customer']->email,
            'phone' => $match['customer']->phone,
            'matched_on' => $match['matched_on'],
        ], app(CustomerResolver::class)->candidates($booking));
    }

    /** @return list<array<string, mixed>> the location's other confirmed bookings on the slot's day, or the preferred day while pending */
    private function sameDay(BookingRequest $booking, string $status, LocationCalendar $calendar): array
    {
        $day = match (true) {
            $booking->booking !== null && $status === BookingStatus::CONFIRMED => $booking->booking->starts_at->setTimezone($calendar->zone())->toDateString(),
            $status === BookingStatus::PENDING => $booking->preferred_date?->toDateString(),
            default => null,
        };

        return $day === null ? [] : LocationBookings::on($calendar, $day, $booking->ulid);
    }

    /** @return array{date: string, time: string, length_min: int} the accept form's starting values */
    private function suggested(BookingRequest $booking, LocationCalendar $calendar): array
    {
        $service = app(ServiceLookup::class)->find($booking->service_id);

        return [
            'date' => $booking->preferred_date?->toDateString() ?? $calendar->today()->addDay()->toDateString(),
            'time' => $booking->preferred_time === null ? '09:00' : substr((string) $booking->preferred_time, 0, 5),
            'length_min' => (int) ($service?->durationMinutes ?: app(Settings::class)->get('booking.default_duration_min', $calendar->location)),
        ];
    }
}
