<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Knuckles\Scribe\Attributes\Authenticated;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Contracts\AuditTrail;
use Pdaleramirez\LaravelBookings\Contracts\SenderIdentity;
use Pdaleramirez\LaravelBookings\Http\Requests\EmailTemplateRequest;
use Pdaleramirez\LaravelBookings\Http\Resources\EmailTemplateResource;
use Pdaleramirez\LaravelBookings\Mail\BookingEmail;
use Pdaleramirez\LaravelBookings\Support\ApiResponse;
use Pdaleramirez\LaravelBookings\Support\DefaultTemplates;
use Pdaleramirez\LaravelBookings\Support\EmailAddresses;
use Pdaleramirez\LaravelBookings\Support\LocationCalendar;
use Pdaleramirez\LaravelBookings\Support\Mail\SampleValues;
use Pdaleramirez\LaravelBookings\Support\Mail\TemplateRenderer;

/**
 * The customer emails: list, save (per owner and key), reset to the default wording, and send a test to
 * oneself.
 */
#[Group('Bookings: email templates', 'The wording of the emails customers get.')]
final class EmailTemplateController extends Controller
{
    private const TESTS_PER_MINUTE = 5;

    private const TEMPLATE = '{"data": {"key": "booking.confirmed", "label": "Booking confirmed", "subject": "Your booking is confirmed – {booking_time}", "body": {"type": "doc", "content": [{"type": "paragraph", "content": [{"type": "text", "text": "Hi {customer_name},"}]}]}, "placeholders": ["customer_name", "service", "reference", "location_name", "location_address", "location_phone", "sender_name", "booking_time"], "is_default": false, "updated_at": "2026-12-01T03:00:00Z", "updated_by": {"id": "01jdz8m4q7b2c3d4e5f6g7h8j9", "name": "Test Admin"}}}';

    #[Endpoint('List email templates', 'The five customer emails in order, with the default wording until edited. `settings.view`.')]
    #[Authenticated]
    #[Response(status: 200, content: '{"data": [{"key": "booking.received", "label": "Request received", "subject": "We\'ve received your booking request ({reference})", "body": {"type": "doc", "content": [{"type": "paragraph", "content": [{"type": "text", "text": "Hi {customer_name},"}]}]}, "placeholders": ["customer_name", "service", "reference", "location_name", "location_address", "location_phone", "sender_name", "preferred_schedule"], "is_default": true, "updated_at": null, "updated_by": null}]}')]
    #[Response(status: 401, content: Examples::UNAUTHENTICATED)]
    #[Response(status: 403, content: Examples::FORBIDDEN)]
    public function index(): JsonResponse
    {
        $saved = Bookings::model('email_template')::query()->with('updatedBy')->get()->keyBy('key');

        return new JsonResponse(['data' => array_map(
            fn (string $key) => (new EmailTemplateResource($saved->get($key) ?? $key))->resolve(),
            DefaultTemplates::keys(),
        )]);
    }

    #[Endpoint('Save an email template', 'The subject and body of one customer email; placeholders must be ones the email offers. `settings.edit`.')]
    #[Authenticated]
    #[Response(status: 200, content: self::TEMPLATE)]
    #[Response(status: 422, content: '{"message": "This text has formatting that isn\'t allowed.", "errors": {"body": ["This text has formatting that isn\'t allowed."]}}')]
    #[Response(status: 401, content: Examples::UNAUTHENTICATED)]
    #[Response(status: 403, content: Examples::FORBIDDEN)]
    public function update(EmailTemplateRequest $request): JsonResponse
    {
        $key = (string) $request->validated('key');
        $model = Bookings::model('email_template');
        $template = $model::query()->where('key', $key)->first() ?? new $model(['key' => $key]);

        $template->forceFill([
            'subject' => (string) $request->validated('subject'),
            'body' => $request->validated('body'),
            'is_active' => true,
            'updated_by' => auth()->id(),
        ])->save();

        app(AuditTrail::class)->record('email_template.updated', $template, ['key' => $key]);

        // 200 whether this is the owner's first edit of the key or not.
        return (new EmailTemplateResource($template->load('updatedBy')))->response()->setStatusCode(200);
    }

    #[Endpoint('Reset an email template', 'Back to the default wording. `settings.edit`.')]
    #[Authenticated]
    #[Response(status: 200, content: '{"data": {"key": "booking.declined", "label": "Request declined", "subject": "About your booking request", "body": {"type": "doc", "content": [{"type": "paragraph", "content": [{"type": "text", "text": "Hi {customer_name},"}]}]}, "placeholders": ["customer_name", "service", "reference", "location_name", "location_address", "location_phone", "sender_name", "preferred_schedule"], "is_default": true, "updated_at": null, "updated_by": null}}')]
    #[Response(status: 422, content: '{"message": "Choose one of the customer emails.", "errors": {"key": ["Choose one of the customer emails."]}}')]
    #[Response(status: 401, content: Examples::UNAUTHENTICATED)]
    #[Response(status: 403, content: Examples::FORBIDDEN)]
    public function reset(EmailTemplateRequest $request): JsonResponse
    {
        $key = (string) $request->validated('key');

        Bookings::model('email_template')::query()->where('key', $key)->get()->each->delete();
        app(AuditTrail::class)->record('email_template.reset', null, ['key' => $key]);

        return (new EmailTemplateResource($key))->response();
    }

    #[Endpoint('Send a test email', 'Queues the template, with sample data (`bookings.templates.sample`), to the signed-in user\'s own email. 5 a minute per user. `settings.edit`.')]
    #[Authenticated]
    #[Response(status: 202, content: Examples::QUEUED)]
    #[Response(status: 429, content: '{"message": "Too many requests.", "code": "too_many_requests", "retry_after": 60}')]
    #[Response(status: 401, content: Examples::UNAUTHENTICATED)]
    #[Response(status: 403, content: Examples::FORBIDDEN)]
    public function test(EmailTemplateRequest $request): JsonResponse
    {
        $key = (string) $request->validated('key');
        $user = $request->user();
        $email = (string) $user?->getAttribute('email');
        // Per user, whichever owner (tenant) they send from.
        $limit = 'bookings.template-test:'.$user?->getAuthIdentifier();

        if (! EmailAddresses::usable($email)) {
            throw ValidationException::withMessages(['key' => Bookings::message('no_email')]);
        }

        // Counted atomically: two sends at once can't both be the fifth.
        if (RateLimiter::attempt($limit, self::TESTS_PER_MINUTE, fn () => true, 60) === false) {
            return ApiResponse::error(429, Bookings::message('rate_limited'), 'too_many_requests', ['retry_after' => RateLimiter::availableIn($limit)]);
        }

        $calendar = LocationCalendar::current();
        $sender = app(SenderIdentity::class)->for($calendar?->location);
        $rendered = app(TemplateRenderer::class)->render($key, SampleValues::for($calendar, $sender));
        $mail = (new BookingEmail($key, $rendered->subject, $rendered->html, $rendered->text, [$email => $user?->getAttribute('name')], [$sender->address, $sender->name], $sender->replyTo, $sender->name))
            ->onConnection(config('bookings.queue.connection'))
            ->onQueue((string) config('bookings.queue.name', 'bookings'));

        Mail::queue($mail);
        app(AuditTrail::class)->record('email_template.test_sent', null, ['key' => $key]);

        return ApiResponse::error(202, Bookings::message('queued'), 'queued');
    }
}
