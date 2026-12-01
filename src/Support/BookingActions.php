<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Calendar\Google\GoogleCalendar;
use Pdaleramirez\LaravelBookings\Contracts\AdminUrls;
use Pdaleramirez\LaravelBookings\Contracts\AuditTrail;
use Pdaleramirez\LaravelBookings\Contracts\CustomerResolver;
use Pdaleramirez\LaravelBookings\Models\Booking;
use Pdaleramirez\LaravelBookings\Models\BookingEvent;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Support\Mail\BookingMailer;

/**
 * Staff decisions. Each runs in one transaction that re-reads the request under a row lock, checks the
 * transition against what it read, writes the request and booking, one history row and one audit entry,
 * and queues the customer's email to go out after commit. A refused action throws InvalidTransition.
 */
final class BookingActions
{
    public function __construct(
        private readonly CustomerResolver $customers,
        private readonly AuditTrail $audit,
        private readonly BookingMailer $mailer,
        private readonly AdminUrls $urls,
        private readonly GoogleCalendar $calendar,
    ) {}

    /** @param array{starts_at: CarbonImmutable, length_min: int, customer_id: ?string, note_to_customer?: ?string} $input */
    public function accept(BookingRequest $request, array $input): BookingRequest
    {
        return $this->locked($request, 'accept', function (BookingRequest $request) use ($input): void {
            $customer = $input['customer_id'] === null
                ? $this->customers->create($request)
                : Bookings::model('customer')::query()->where('ulid', strtolower($input['customer_id']))->firstOrFail();

            $model = Bookings::model('booking');
            $ulid = strtolower((string) Str::ulid());
            $start = $input['starts_at']->utc();

            /** @var Booking $booking */
            $booking = (new $model)->forceFill([
                'ulid' => $ulid,
                Bookings::column('location') => $request->locationKey(),
                Bookings::column('customer') => $customer->getKey(),
                'starts_at' => $start,
                'ends_at' => $start->addMinutes((int) $input['length_min']),
                'status' => Booking::CONFIRMED,
                'source' => 'website',
                'confirmed_at' => now(),
                'created_by' => auth()->id(),
                'ics_uid' => "booking-{$ulid}@".$this->uidHost($request),
                'ics_sequence' => 0,
                'google_sync_status' => 'off',
            ]);
            $booking->save();
            $this->calendar->queue($booking);

            $request->forceFill([
                'status' => BookingRequest::ACCEPTED,
                Bookings::column('customer') => $customer->getKey(),
                Bookings::column('booking') => $booking->getKey(),
                'decided_by' => auth()->id(),
                'decided_at' => now(),
            ])->save();
            $request->setRelation('booking', $booking);

            $event = $this->history($request, 'confirmed', BookingStatus::PENDING, BookingStatus::CONFIRMED, null, $start, $input['note_to_customer'] ?? null);
            $this->record('booking.confirmed', $request, BookingStatus::PENDING, BookingStatus::CONFIRMED, ['starts_at' => self::iso($start), 'ends_at' => self::iso($booking->ends_at)]);
            $this->mailer->decided($request, $event, 'booking.confirmed', $input['note_to_customer'] ?? null);
        });
    }

    /** @param array{reason: string, note_to_customer?: ?string} $input */
    public function decline(BookingRequest $request, array $input): BookingRequest
    {
        return $this->locked($request, 'decline', function (BookingRequest $request) use ($input): void {
            $request->forceFill([
                'status' => BookingRequest::DECLINED,
                'decline_reason' => $input['reason'],
                'decided_by' => auth()->id(),
                'decided_at' => now(),
            ])->save();

            $event = $this->history($request, 'declined', BookingStatus::PENDING, BookingStatus::DECLINED, null, null, $input['note_to_customer'] ?? null);
            $this->record('booking.declined', $request, BookingStatus::PENDING, BookingStatus::DECLINED);
            $this->mailer->decided($request, $event, 'booking.declined', $input['note_to_customer'] ?? null);
        });
    }

    /** @param array{starts_at: CarbonImmutable, length_min: int, note_to_customer?: ?string} $input */
    public function reschedule(BookingRequest $request, array $input): BookingRequest
    {
        return $this->locked($request, 'reschedule', function (BookingRequest $request) use ($input): void {
            $booking = $request->booking;
            $old = $booking->starts_at;
            $start = $input['starts_at']->utc();

            $booking->forceFill([
                'starts_at' => $start,
                'ends_at' => $start->addMinutes((int) $input['length_min']),
                'ics_sequence' => $booking->ics_sequence + 1,
            ])->save();
            $this->calendar->queue($booking);

            $event = $this->history($request, 'rescheduled', BookingStatus::CONFIRMED, BookingStatus::CONFIRMED, $old, $start, $input['note_to_customer'] ?? null);
            $this->record('booking.rescheduled', $request, BookingStatus::CONFIRMED, BookingStatus::CONFIRMED, ['old_starts_at' => self::iso($old), 'starts_at' => self::iso($start), 'ends_at' => self::iso($booking->ends_at)]);
            $this->mailer->decided($request, $event, 'booking.rescheduled', $input['note_to_customer'] ?? null, $old);
        });
    }

    /** @param array{reason: string, note_to_customer?: ?string} $input */
    public function cancel(BookingRequest $request, array $input): BookingRequest
    {
        return $this->locked($request, 'cancel', function (BookingRequest $request) use ($input): void {
            $booking = $request->booking;

            $booking->forceFill([
                'status' => Booking::CANCELLED,
                'cancel_reason' => $input['reason'],
                'cancelled_at' => now(),
                'ics_sequence' => $booking->ics_sequence + 1,
            ])->save();
            // Also when not connected now: a booking with a sync behind it may have an event to remove.
            $this->calendar->queue($booking, force: $booking->google_sync_status !== 'off');

            $event = $this->history($request, 'cancelled', BookingStatus::CONFIRMED, BookingStatus::CANCELLED, $booking->starts_at, null, $input['note_to_customer'] ?? null);
            $this->record('booking.cancelled', $request, BookingStatus::CONFIRMED, BookingStatus::CANCELLED, ['starts_at' => self::iso($booking->starts_at)]);
            $this->mailer->decided($request, $event, 'booking.cancelled', $input['note_to_customer'] ?? null);
        });
    }

    /**
     * Sends $eventId's customer email again: only the request's latest history row, and only when its email
     * failed (an older one would contradict the booking as it is now), and only to an address. Throws
     * NothingToRetry otherwise.
     */
    public function resendEmail(BookingRequest $request, int $eventId): void
    {
        $request->getConnection()->transaction(function () use ($request, $eventId): void {
            $locked = $this->reread($request);
            // Locked too: two resends at once queue one email.
            $latest = $locked->events()->latest('id')->lockForUpdate()->first();

            if ($latest === null || $latest->getKey() !== $eventId || $latest->email_status !== 'failed' || ! BookingMailer::resends($latest)) {
                throw new NothingToRetry;
            }

            // No address to send to: nothing queued, nothing recorded.
            $key = $this->mailer->resend($locked, $latest) ?? throw new NothingToRetry;
            $this->audit->record('booking.email_resent', $locked, ['reference' => $locked->reference, 'event_id' => $latest->getKey(), 'template_key' => $key]);
        });
    }

    /** Queues a failed calendar sync again (only `failed`; NothingToRetry otherwise). */
    public function retryCalendar(BookingRequest $request): void
    {
        $request->getConnection()->transaction(function () use ($request): void {
            $locked = $this->reread($request);

            if ($locked->booking?->google_sync_status !== 'failed') {
                throw new NothingToRetry;
            }

            $this->calendar->queue($locked->booking, force: true);

            $this->audit->record('booking.calendar_retried', $locked, ['reference' => $locked->reference]);
        });
    }

    /** Soft-deletes the request and its booking, in any status. No email. */
    public function delete(BookingRequest $request): void
    {
        $request->getConnection()->transaction(function () use ($request): void {
            $locked = $this->reread($request);
            $status = BookingStatus::of($locked);

            // An event in Google is removed once the booking is deleted, including one an insert still in flight
            // is about to store: that sync runs first (one at a time per booking), then this one deletes it.
            if ($locked->booking !== null) {
                $this->calendar->queue($locked->booking, force: $locked->booking->google_sync_status !== 'off');
            }

            $locked->booking?->delete();
            $locked->delete();

            $this->audit->record('booking.deleted', $locked, ['reference' => $locked->reference, 'status' => $status]);
        });
    }

    /** @param Closure(BookingRequest): void $write */
    private function locked(BookingRequest $request, string $action, Closure $write): BookingRequest
    {
        $request->getConnection()->transaction(function () use ($request, $action, $write): void {
            $locked = $this->reread($request);
            $status = BookingStatus::of($locked);

            // An accepted request without a booking (data from elsewhere) has nothing to move or cancel.
            if (! BookingTransitions::allows($action, $status) || (in_array($action, ['reschedule', 'cancel'], true) && $locked->booking === null)) {
                throw new InvalidTransition($status);
            }

            $write($locked);
        });

        return BookingLookup::find($request->ulid);
    }

    private function reread(BookingRequest $request): BookingRequest
    {
        $locked = Bookings::model('booking_request')::query()->lockForUpdate()->findOrFail($request->getKey());
        $locked->setRelation('booking', $locked->booking()->lockForUpdate()->first());

        return $locked;
    }

    private function history(BookingRequest $request, string $action, string $from, string $to, ?CarbonImmutable $old, ?CarbonImmutable $new, ?string $note): BookingEvent
    {
        return Bookings::model('booking_event')::query()->create([
            'booking_request_id' => $request->getKey(),
            Bookings::column('booking') => $request->getAttribute(Bookings::column('booking')),
            'action' => $action,
            'from_status' => $from,
            'to_status' => $to,
            'old_starts_at' => $old,
            'new_starts_at' => $new,
            Bookings::column('note') => filled($note) ? $note : null,
            'email_status' => 'none',
            'user_id' => auth()->id(),
            'created_at' => now(),
        ]);
    }

    /** IDs, the reference, statuses and times only: never names, contact details, notes or reasons. */
    private function record(string $event, BookingRequest $request, string $from, string $to, array $times = []): void
    {
        $this->audit->record($event, $request, ['reference' => $request->reference, 'from' => $from, 'to' => $to, ...$times]);
    }

    /** The calendar UID's domain: the trusted host of the request's admin link. */
    private function uidHost(BookingRequest $request): string
    {
        return (string) (parse_url($this->urls->bookingRequest($request), PHP_URL_HOST) ?: 'localhost');
    }

    private static function iso(?CarbonImmutable $time): ?string
    {
        return $time?->toIso8601ZuluString();
    }
}
