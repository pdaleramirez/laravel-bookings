<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support\Mail;

use Carbon\CarbonImmutable;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Contracts\SenderIdentity;
use Pdaleramirez\LaravelBookings\Contracts\Settings;
use Pdaleramirez\LaravelBookings\Defaults\SettingsSenderIdentity;
use Pdaleramirez\LaravelBookings\Ics\IcsBuilder;
use Pdaleramirez\LaravelBookings\Ics\Invite;
use Pdaleramirez\LaravelBookings\Jobs\SendBookingEmail;
use Pdaleramirez\LaravelBookings\Models\BookingEvent;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Support\EmailAddresses;
use Pdaleramirez\LaravelBookings\Support\LocationCalendar;
use Pdaleramirez\LaravelBookings\Values\Sender;

/**
 * Records each booking email as a `messages` row and queues it (after commit). Call it inside the
 * transaction that stores what the email is about, so a rollback keeps neither.
 */
final class BookingMailer
{
    /** The `messages` columns' sizes: a longer value is stored cut, and sent in full. */
    private const TO_MAX = 1000;

    private const SUBJECT_MAX = 255;

    /** The customer email each history action sends, and the invite method it carries. */
    private const EMAILS = [
        'requested' => ['booking.received', null],
        'confirmed' => ['booking.confirmed', Invite::REQUEST],
        'declined' => ['booking.declined', null],
        'rescheduled' => ['booking.rescheduled', Invite::REQUEST],
        'cancelled' => ['booking.cancelled', Invite::CANCEL],
    ];

    public function __construct(
        private readonly SenderIdentity $senders,
        private readonly Settings $settings,
        private readonly TemplateRenderer $renderer,
        private readonly IcsBuilder $ics,
    ) {}

    /**
     * A stored public request: "request received" to the customer (its history row follows it) and one
     * notification to the location's inboxes, which reply to the customer.
     */
    public function requested(BookingRequest $request, LocationCalendar $calendar, BookingEvent $event, string $adminUrl): void
    {
        $sender = $this->senders->for($calendar->location);
        $values = RequestValues::for($request, $calendar, $sender);

        // A request a host made without the customer's address emails only the location; its history row
        // keeps `none`.
        $this->received($request, $event);

        $inboxes = SettingsSenderIdentity::emails($this->settings->get('booking.notification_emails', $calendar->location));

        if ($inboxes !== []) {
            $replies = EmailAddresses::usable($request->email) ? [$request->email => $request->name] : $sender->replyTo;
            $this->queue($request, (string) config('bookings.mail.notification_key', 'booking.notification'), $this->notification($request, $values, $adminUrl), array_fill_keys($inboxes, null), $sender, $replies);
        }
    }

    /**
     * A staff decision: `booking.confirmed`, `booking.declined`, `booking.rescheduled` or `booking.cancelled`
     * to the customer, with the staff note after the body. Its history row follows it; a request without
     * the customer's address emails nobody and the row keeps `none`.
     */
    public function decided(BookingRequest $request, BookingEvent $event, string $key, ?string $note = null, ?CarbonImmutable $previousStart = null): void
    {
        if (! EmailAddresses::usable($request->email)) {
            return;
        }

        $calendar = LocationCalendar::of($request);
        $sender = $this->senders->for($calendar->location);
        $values = RequestValues::for($request, $calendar, $sender);
        $start = $request->booking?->starts_at;

        if ($start !== null) {
            $values['booking_time'] = RequestValues::bookingTime($start, $calendar);
        }

        if ($previousStart !== null) {
            $values['previous_booking_time'] = RequestValues::bookingTime($previousStart, $calendar);
        }

        $note = filled($note) ? (string) $note : null;

        $this->queue($request, $key, $this->renderer->render($key, $values, $note), [$request->email => $request->name], $sender, $sender->replyTo, $event, $this->invite($request, $key, $calendar, $sender, $values));
    }

    /** Whether $event's customer email can be sent again: an action that sends one. */
    public static function resends(BookingEvent $event): bool
    {
        return isset(self::EMAILS[$event->action]);
    }

    /**
     * $event's customer email again, rendered from the request and booking as they are now, with the note
     * it had and, for a reschedule, the start it moved from. Returns its template key, or null when the
     * request has no address to send to (nothing is queued).
     */
    public function resend(BookingRequest $request, BookingEvent $event): ?string
    {
        if (! EmailAddresses::usable($request->email)) {
            return null;
        }

        [$key] = self::EMAILS[$event->action];

        $event->action === 'requested'
            ? $this->received($request, $event)
            : $this->decided($request, $event, $key, $event->note(), $event->action === 'rescheduled' ? $event->old_starts_at : null);

        return $key;
    }

    private function received(BookingRequest $request, BookingEvent $event): void
    {
        if (! EmailAddresses::usable($request->email)) {
            return;
        }

        $calendar = LocationCalendar::of($request);
        $sender = $this->senders->for($calendar->location);

        $this->queue($request, 'booking.received', $this->renderer->render('booking.received', RequestValues::for($request, $calendar, $sender)), [$request->email => $request->name], $sender, $sender->replyTo, $event);
    }

    /**
     * The calendar invite for a booking email (confirmed, rescheduled: REQUEST; cancelled: CANCEL), or null
     * when the email has none or the `booking.attach_ics` setting is off.
     *
     * @return array{name: string, data: string, mime: string}|null
     */
    private function invite(BookingRequest $request, string $key, LocationCalendar $calendar, Sender $sender, array $values): ?array
    {
        $method = collect(self::EMAILS)->firstWhere(0, $key)[1] ?? null;
        $booking = $request->booking;

        if ($method === null || $booking === null || ! $this->settings->get('booking.attach_ics', $calendar->location)) {
            return null;
        }

        $location = $calendar->location;
        $organizer = array_key_first($sender->replyTo) ?? $sender->address;

        $data = $this->ics->build(new Invite(
            method: $method,
            uid: (string) $booking->ics_uid,
            sequence: (int) $booking->ics_sequence,
            start: $booking->starts_at,
            end: $booking->ends_at,
            summary: (string) __('bookings::mail.ics_summary', ['service' => $values['service'], 'location' => $location->name]),
            location: implode(', ', array_filter([$location->name, (string) $location->address], filled(...))),
            organizerEmail: (string) $organizer,
            organizerName: $sender->name,
            attendeeEmail: (string) $request->email,
            attendeeName: $request->name,
        ));

        return [
            'name' => (string) config('bookings.ics.filename', 'booking.ics'),
            'data' => $data,
            'mime' => "text/calendar; charset=UTF-8; method={$method}",
        ];
    }

    /** The fixed text the location's inboxes get. */
    private function notification(BookingRequest $request, array $values, string $adminUrl): RenderedEmail
    {
        $t = fn (string $key, array $replace = []) => (string) __("bookings::mail.notification.{$key}", $replace);

        $lines = [
            $t('heading'),
            '',
            $t('name', ['value' => $request->name]),
            $t('email', ['value' => filled($request->email) ? $request->email : $t('not_provided')]),
            $t('phone', ['value' => filled($request->phone) ? $request->phone : $t('not_provided')]),
            $t('service', ['value' => $values['service']]),
            $t('date', ['value' => RequestValues::date($request)]),
            $t('time', ['value' => RequestValues::time($request)]),
            '',
            $t('reference', ['value' => $request->reference]),
            $t('consent'),
            $t('not_confirmed'),
            $adminUrl,
        ];

        $text = implode("\n", $lines);
        $html = implode('', array_map(fn (string $paragraph) => '<p>'.nl2br(e($paragraph), false).'</p>', explode("\n\n", $text)));

        return new RenderedEmail($t('subject', ['reference' => $request->reference, 'service' => $values['service']]), $html, $text);
    }

    /**
     * @param  array<string, ?string>  $recipients
     * @param  array<string, ?string>  $replies
     * @param  array{name: string, data: string, mime: string}|null  $attachment
     */
    private function queue(BookingRequest $request, string $key, RenderedEmail $email, array $recipients, Sender $sender, array $replies, ?BookingEvent $event = null, ?array $attachment = null): void
    {
        $message = Bookings::model('message')::query()->create([
            Bookings::column('customer') => $request->getAttribute(Bookings::column('customer')),
            Bookings::column('booking') => $request->getAttribute(Bookings::column('booking')),
            'booking_request_id' => $request->getKey(),
            'channel' => 'email',
            'direction' => 'out',
            'to' => mb_substr(implode(', ', array_keys($recipients)), 0, self::TO_MAX),
            'subject' => mb_substr($email->subject, 0, self::SUBJECT_MAX),
            'body' => $email->text,
            'template_key' => $key,
            'status' => 'queued',
            'sent_by' => auth()->id(),
        ]);

        $event?->forceFill(['email_status' => 'queued'])->save();

        SendBookingEmail::dispatch(
            $message->getKey(),
            $event?->getKey(),
            $message->getAttribute(Bookings::column('owner')) ?? Bookings::ownerKey(),
            $key,
            $email->subject,
            $email->html,
            $email->text,
            $recipients,
            [$sender->address, $sender->name],
            $replies,
            $sender->name,
            $attachment,
        );
    }
}
