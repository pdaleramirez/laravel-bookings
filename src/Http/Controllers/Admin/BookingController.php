<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Routing\Controller;
use Knuckles\Scribe\Attributes\Authenticated;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\UrlParam;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Contracts\AuditTrail;
use Pdaleramirez\LaravelBookings\Contracts\Settings;
use Pdaleramirez\LaravelBookings\Contracts\UserPresenter;
use Pdaleramirez\LaravelBookings\Http\Requests\BookingDayRequest;
use Pdaleramirez\LaravelBookings\Http\Requests\BookingListRequest;
use Pdaleramirez\LaravelBookings\Http\Resources\BookingListResource;
use Pdaleramirez\LaravelBookings\Http\Resources\BookingResource;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Models\CalendarConnection;
use Pdaleramirez\LaravelBookings\Support\BookingActions;
use Pdaleramirez\LaravelBookings\Support\BookingLookup;
use Pdaleramirez\LaravelBookings\Support\BookingQueries;
use Pdaleramirez\LaravelBookings\Support\BookingStatus;
use Pdaleramirez\LaravelBookings\Support\LocationBookings;
use Pdaleramirez\LaravelBookings\Support\LocationCalendar;
use Pdaleramirez\LaravelBookings\Support\ServiceLookup;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The bookings list, booking page, day view, summary and export. The export's rows, the list's date
 * filters, `customer_candidates`, `same_day` and deleting come with the next version.
 */
#[Group('Bookings: admin', 'Booking requests and the bookings they became.')]
final class BookingController extends Controller
{
    private const EXPORT_LIMIT = 10000;

    #[Endpoint('List bookings', 'Paginated. Opens on `pending`, oldest first. `meta.counts` gives each status\'s count with the other filters applied. `bookings.view`.')]
    #[Authenticated]
    #[Response(status: 200, content: Examples::BOOKING_LIST)]
    #[Response(status: 422, content: '{"message": "The selected status is invalid.", "errors": {"status": ["The selected status is invalid."]}}')]
    #[Response(status: 401, content: Examples::UNAUTHENTICATED)]
    #[Response(status: 403, content: Examples::FORBIDDEN)]
    public function index(BookingListRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $base = fn () => BookingQueries::filter(Bookings::model('booking_request')::query(), $filters);
        $status = $request->status();

        $page = BookingQueries::order(BookingQueries::status($base(), $status), $status, $filters)
            ->with(['booking', 'latestEvent'])
            ->paginate((int) ($filters['per_page'] ?? 25));

        app(ServiceLookup::class)->preload($page->getCollection()->pluck('service_id'));

        $counts = [];

        foreach (BookingStatus::ALL as $each) {
            $counts[$each] = BookingQueries::status($base(), $each)->count();
        }

        return BookingListResource::collection($page)->additional(['meta' => ['counts' => $counts]]);
    }

    #[Endpoint('Export bookings', 'A CSV of the list for the same filters, at most 10,000 rows. `bookings.view`; recorded in the audit log.')]
    #[Authenticated]
    #[Response(status: 200, description: '`text/csv`, `Content-Disposition: attachment; filename="bookings-2026-12-01.csv"`.', content: "reference,status,requested_at,name,email,phone,service,preferred_date,preferred_time,slot_start,length_min,decided_by,google_sync_status\n")]
    #[Response(status: 401, content: Examples::UNAUTHENTICATED)]
    #[Response(status: 403, content: Examples::FORBIDDEN)]
    public function export(BookingListRequest $request): StreamedResponse
    {
        $filters = $request->validated();
        $status = $request->status();
        $calendar = LocationCalendar::current();
        $zone = $calendar?->zone() ?? LocationCalendar::fallbackZone();
        $name = 'bookings-'.CarbonImmutable::now($zone)->toDateString().'.csv';

        $rows = BookingQueries::order(BookingQueries::status(BookingQueries::filter(Bookings::model('booking_request')::query(), $filters), $status), $status, $filters)
            ->with(['booking', 'decidedBy'])
            ->limit(self::EXPORT_LIMIT)
            ->get();

        // The search is often a name, phone number or email: only whether there was one.
        app(AuditTrail::class)->record('booking.exported', null, [
            'filters' => array_diff_key($filters, ['search' => true]),
            'search' => filled($filters['search'] ?? null),
            'rows' => $rows->count(),
        ]);

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, (array) config('bookings.export.headings', []), ',', '"', '\\');

            foreach ($rows as $row) {
                fputcsv($out, array_map(self::csvCell(...), $this->exportRow($row)), ',', '"', '\\');
            }

            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    #[Endpoint('Bookings summary', 'For the dashboard: pending count, today\'s bookings (location-local, each with its location\'s `timezone`), Google Calendar and email health, and whether the spam check is on. `bookings.view`.')]
    #[Authenticated]
    #[Response(status: 200, content: Examples::SUMMARY)]
    #[Response(status: 401, content: Examples::UNAUTHENTICATED)]
    #[Response(status: 403, content: Examples::FORBIDDEN)]
    public function summary(): JsonResponse
    {
        $calendar = LocationCalendar::current();
        $pending = Bookings::model('booking_request')::query()->where('status', BookingRequest::PENDING);
        $connection = Bookings::model('calendar_connection')::query()->where('provider', CalendarConnection::GOOGLE)->first();

        return new JsonResponse(['data' => [
            'pending_count' => (clone $pending)->count(),
            'oldest_pending_at' => CarbonImmutable::make((clone $pending)->min('created_at'))?->toIso8601ZuluString(),
            'today' => $calendar === null ? [] : LocationBookings::on($calendar, $calendar->today()->toDateString(), withService: true, withZone: true),
            'calendar' => [
                'status' => $connection === null || $connection->status === 'disconnected' ? 'not_connected' : $connection->status,
                'failed_count' => Bookings::model('booking')::query()->where('google_sync_status', 'failed')->count(),
            ],
            'email' => ['failed_count_7d' => Bookings::model('message')::query()->where('status', 'failed')->where('created_at', '>=', now()->subDays(7))->count()],
            'spam_check' => filled(app(Settings::class)->get('integrations.turnstile_secret_key')) ? 'on' : 'off',
        ]]);
    }

    #[Endpoint('Visits on a day', 'The location\'s confirmed bookings on one location-local day, for the clash warning. `bookings.view`.')]
    #[Authenticated]
    #[Response(status: 200, content: Examples::DAY)]
    #[Response(status: 422, content: '{"message": "The date field must match the format Y-m-d.", "errors": {"date": ["The date field must match the format Y-m-d."]}}')]
    #[Response(status: 401, content: Examples::UNAUTHENTICATED)]
    #[Response(status: 403, content: Examples::FORBIDDEN)]
    public function day(BookingDayRequest $request): JsonResponse
    {
        $calendar = LocationCalendar::current();

        return new JsonResponse([
            'data' => $calendar === null ? [] : LocationBookings::on($calendar, (string) $request->validated('date'), $request->validated('except')),
            'timezone' => $calendar?->zone() ?? LocationCalendar::fallbackZone(),
        ]);
    }

    #[Endpoint('Get a booking', 'The request, consent record, customer, booking, history and the actions this user may take. `bookings.view`.')]
    #[Authenticated]
    #[UrlParam('booking', 'string', 'The booking `id`.', example: '01jeb2c3d4e5f6g7h8j9k0m1n2')]
    #[Response(status: 200, content: Examples::BOOKING)]
    #[Response(status: 404, content: Examples::NOT_FOUND)]
    #[Response(status: 401, content: Examples::UNAUTHENTICATED)]
    #[Response(status: 403, content: Examples::FORBIDDEN)]
    public function detail(string $booking): BookingResource
    {
        return new BookingResource(BookingLookup::find($booking));
    }

    #[Endpoint('Delete a booking', 'Soft-deletes the request and its booking in any status; no email. A confirmed future booking also leaves Google Calendar. `bookings.delete`.')]
    #[Authenticated]
    #[UrlParam('booking', 'string', 'The booking `id`.', example: '01jeb2c3d4e5f6g7h8j9k0m1n2')]
    #[Response(status: 204)]
    #[Response(status: 404, content: Examples::NOT_FOUND)]
    #[Response(status: 401, content: Examples::UNAUTHENTICATED)]
    #[Response(status: 403, content: Examples::FORBIDDEN)]
    public function remove(string $booking): HttpResponse
    {
        app(BookingActions::class)->delete(BookingLookup::find($booking));

        return response()->noContent();
    }

    /** @return list<string> one export row, in the order of `export.headings` */
    private function exportRow(BookingRequest $request): array
    {
        $zone = LocationCalendar::of($request)->zone();
        $slot = $request->booking;

        return [
            (string) $request->reference,
            BookingStatus::of($request),
            (string) $request->created_at?->setTimezone($zone)->format('Y-m-d H:i'),
            (string) $request->name,
            (string) $request->email,
            (string) $request->phone,
            (string) $request->service_name,
            (string) $request->preferred_date?->toDateString(),
            $request->preferred_time === null ? '' : substr((string) $request->preferred_time, 0, 5),
            $slot === null ? '' : $slot->starts_at->setTimezone($zone)->format('Y-m-d H:i'),
            $slot === null ? '' : (string) $slot->lengthMinutes(),
            (string) (app(UserPresenter::class)->present($request->decidedBy)['name'] ?? ''),
            (string) $slot?->google_sync_status,
        ];
    }

    /** A cell a spreadsheet would read as a formula gets a leading apostrophe. */
    private static function csvCell(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
