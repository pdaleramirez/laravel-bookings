<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Http\Controllers\Admin;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Knuckles\Scribe\Attributes\Authenticated;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\UrlParam;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Http\Requests\BookingDecisionRequest;
use Pdaleramirez\LaravelBookings\Http\Requests\BookingSlotRequest;
use Pdaleramirez\LaravelBookings\Http\Resources\BookingResource;
use Pdaleramirez\LaravelBookings\Support\ApiResponse;
use Pdaleramirez\LaravelBookings\Support\BookingActions;
use Pdaleramirez\LaravelBookings\Support\BookingLookup;
use Pdaleramirez\LaravelBookings\Support\InvalidTransition;
use Pdaleramirez\LaravelBookings\Support\LocationBookings;
use Pdaleramirez\LaravelBookings\Support\NothingToRetry;

/**
 * Staff decisions and retries. Each decision saves through BookingActions and answers the booking as
 * saved; the retries answer whether there is something to retry.
 */
#[Group('Bookings: admin', 'Booking requests and the bookings they became.')]
final class BookingActionController extends Controller
{
    #[Endpoint('Accept a booking', 'Pending → confirmed. Creates the booking at the location-local date and time, with the customer chosen (or a new one), emails the customer with an .ics invite and adds the booking to Google Calendar. `clashes` lists overlapping confirmed bookings (allowed). `bookings.act`.')]
    #[Authenticated]
    #[UrlParam('booking', 'string', 'The booking `id`.', example: '01jeb2c3d4e5f6g7h8j9k0m1n2')]
    #[Response(status: 200, content: Examples::BOOKING_WITH_CLASHES)]
    #[Response(status: 409, description: 'The booking\'s status doesn\'t allow this action.', content: Examples::INVALID_TRANSITION)]
    #[Response(status: 422, content: '{"message": "The booking time is in the past.", "errors": {"date": ["The booking time is in the past."]}}')]
    #[Response(status: 404, content: Examples::NOT_FOUND)]
    #[Response(status: 401, content: Examples::UNAUTHENTICATED)]
    #[Response(status: 403, content: Examples::FORBIDDEN)]
    public function accept(BookingSlotRequest $request, string $booking): JsonResponse
    {
        return $this->act(fn (BookingActions $actions) => $actions->accept($request->booking(), [
            'starts_at' => $request->startsAt(),
            'length_min' => (int) $request->validated('length_min'),
            'customer_id' => $request->validated('customer_id'),
            'note_to_customer' => $request->validated('note_to_customer'),
        ]), clashes: true);
    }

    #[Endpoint('Decline a booking', 'Pending → declined. Emails the customer (no .ics). The reason is internal. `bookings.act`.')]
    #[Authenticated]
    #[UrlParam('booking', 'string', 'The booking `id`.', example: '01jeb2c3d4e5f6g7h8j9k0m1n2')]
    #[Response(status: 200, content: Examples::BOOKING)]
    #[Response(status: 409, description: 'The booking\'s status doesn\'t allow this action.', content: Examples::INVALID_TRANSITION)]
    #[Response(status: 422, content: '{"message": "Give a short reason. Staff see it; the customer doesn\'t.", "errors": {"reason": ["Give a short reason. Staff see it; the customer doesn\'t."]}}')]
    #[Response(status: 404, content: Examples::NOT_FOUND)]
    #[Response(status: 401, content: Examples::UNAUTHENTICATED)]
    #[Response(status: 403, content: Examples::FORBIDDEN)]
    public function decline(BookingDecisionRequest $request, string $booking): JsonResponse
    {
        return $this->act(fn (BookingActions $actions) => $actions->decline($request->booking(), [
            'reason' => (string) $request->validated('reason'),
            'note_to_customer' => $request->validated('note_to_customer'),
        ]));
    }

    #[Endpoint('Reschedule a booking', 'Confirmed → confirmed at a new time. Emails the customer an updated .ics and moves the Google Calendar event. `clashes` lists overlapping confirmed bookings. `bookings.act`.')]
    #[Authenticated]
    #[UrlParam('booking', 'string', 'The booking `id`.', example: '01jeb2c3d4e5f6g7h8j9k0m1n2')]
    #[Response(status: 200, content: Examples::BOOKING_WITH_CLASHES)]
    #[Response(status: 409, description: 'The booking\'s status doesn\'t allow this action.', content: Examples::INVALID_TRANSITION)]
    #[Response(status: 422, content: '{"message": "Choose a length between 5 minutes and 8 hours.", "errors": {"length_min": ["Choose a length between 5 minutes and 8 hours."]}}')]
    #[Response(status: 404, content: Examples::NOT_FOUND)]
    #[Response(status: 401, content: Examples::UNAUTHENTICATED)]
    #[Response(status: 403, content: Examples::FORBIDDEN)]
    public function reschedule(BookingSlotRequest $request, string $booking): JsonResponse
    {
        return $this->act(fn (BookingActions $actions) => $actions->reschedule($request->booking(), [
            'starts_at' => $request->startsAt(),
            'length_min' => (int) $request->validated('length_min'),
            'note_to_customer' => $request->validated('note_to_customer'),
        ]), clashes: true);
    }

    #[Endpoint('Cancel a booking', 'Confirmed → cancelled. Emails the customer an .ics cancellation and removes the Google Calendar event. The reason is internal. `bookings.act`.')]
    #[Authenticated]
    #[UrlParam('booking', 'string', 'The booking `id`.', example: '01jeb2c3d4e5f6g7h8j9k0m1n2')]
    #[Response(status: 200, content: Examples::BOOKING)]
    #[Response(status: 409, description: 'The booking\'s status doesn\'t allow this action.', content: Examples::INVALID_TRANSITION)]
    #[Response(status: 422, content: '{"message": "Give a short reason. Staff see it; the customer doesn\'t.", "errors": {"reason": ["Give a short reason. Staff see it; the customer doesn\'t."]}}')]
    #[Response(status: 404, content: Examples::NOT_FOUND)]
    #[Response(status: 401, content: Examples::UNAUTHENTICATED)]
    #[Response(status: 403, content: Examples::FORBIDDEN)]
    public function cancel(BookingDecisionRequest $request, string $booking): JsonResponse
    {
        return $this->act(fn (BookingActions $actions) => $actions->cancel($request->booking(), [
            'reason' => (string) $request->validated('reason'),
            'note_to_customer' => $request->validated('note_to_customer'),
        ]));
    }

    #[Endpoint('Retry Google Calendar', 'Queues the sync again when the booking\'s last sync failed. `bookings.act`.')]
    #[Authenticated]
    #[UrlParam('booking', 'string', 'The booking `id`.', example: '01jeb2c3d4e5f6g7h8j9k0m1n2')]
    #[Response(status: 202, content: Examples::QUEUED)]
    #[Response(status: 409, description: 'The last sync didn\'t fail.', content: Examples::NOTHING_TO_RETRY)]
    #[Response(status: 404, content: Examples::NOT_FOUND)]
    #[Response(status: 401, content: Examples::UNAUTHENTICATED)]
    #[Response(status: 403, content: Examples::FORBIDDEN)]
    public function calendarSync(string $booking): JsonResponse
    {
        try {
            app(BookingActions::class)->retryCalendar(BookingLookup::find($booking));
        } catch (NothingToRetry) {
            return $this->nothingToRetry();
        }

        return $this->queued();
    }

    #[Endpoint('Resend an email', 'Queues the email of the booking\'s latest history event again, when it failed. An older event\'s email is never resent. `bookings.act`.')]
    #[Authenticated]
    #[UrlParam('booking', 'string', 'The booking `id`.', example: '01jeb2c3d4e5f6g7h8j9k0m1n2')]
    #[UrlParam('event', 'integer', 'The history event `id`.', example: 2)]
    #[Response(status: 202, content: Examples::QUEUED)]
    #[Response(status: 409, description: 'Not the latest event, or its email didn\'t fail.', content: Examples::NOTHING_TO_RETRY)]
    #[Response(status: 404, content: Examples::NOT_FOUND)]
    #[Response(status: 401, content: Examples::UNAUTHENTICATED)]
    #[Response(status: 403, content: Examples::FORBIDDEN)]
    public function resendEmail(string $booking, string $event): JsonResponse
    {
        $found = BookingLookup::find($booking);
        $found->events->firstWhere('id', (int) $event) ?? abort(404);

        try {
            app(BookingActions::class)->resendEmail($found, (int) $event);
        } catch (NothingToRetry) {
            return $this->nothingToRetry();
        }

        return $this->queued();
    }

    /** Runs a decision and answers the saved booking (and its clashes), or 409 when the status changed. */
    private function act(Closure $action, bool $clashes = false): JsonResponse
    {
        try {
            $saved = $action(app(BookingActions::class));
        } catch (InvalidTransition $e) {
            return ApiResponse::error(409, Bookings::message("status_{$e->status}"), 'invalid_transition', ['status' => $e->status]);
        }

        $resource = new BookingResource($saved);

        return ($clashes ? $resource->additional(['clashes' => LocationBookings::overlapping($saved->booking, $saved->ulid)]) : $resource)->response();
    }

    private function queued(): JsonResponse
    {
        return ApiResponse::error(202, Bookings::message('queued'), 'queued');
    }

    private function nothingToRetry(): JsonResponse
    {
        return ApiResponse::error(409, Bookings::message('nothing_to_retry'), 'nothing_to_retry');
    }
}
