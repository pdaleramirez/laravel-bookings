<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Contracts\ServiceCatalog;
use Pdaleramirez\LaravelBookings\Contracts\Settings;
use Pdaleramirez\LaravelBookings\Support\EmailAddresses;
use Pdaleramirez\LaravelBookings\Support\LocationCalendar;
use Pdaleramirez\LaravelBookings\Values\BookableService;

/**
 * The public booking request. A filled honeypot (`company`) skips validation: the controller answers
 * it like a success and keeps nothing.
 */
final class PublicBookingRequest extends FormRequest
{
    public const CONSULTATION = 'consultation';

    private ?LocationCalendar $calendar = null;

    public function isHoneypot(): bool
    {
        return filled($this->input('company'));
    }

    public function validateResolved(): void
    {
        if (! $this->isHoneypot()) {
            parent::validateResolved();
        }
    }

    public function calendar(): ?LocationCalendar
    {
        return $this->calendar ??= LocationCalendar::current();
    }

    /** The service asked for (validated), or null for a consultation. */
    public function service(): ?BookableService
    {
        $id = (string) $this->validated('service_id');

        return $id === self::CONSULTATION ? null : app(ServiceCatalog::class)->bookable($id);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'uuid:4'],
            'service_id' => ['required', 'string', 'max:64', $this->bookableService(...)],
            'preferred_date' => ['nullable', 'date_format:Y-m-d', $this->preferredDate(...)],
            'preferred_time' => ['required', 'string', 'max:20', $this->offeredTime(...)],
            'name' => ['required', 'string', 'max:100', 'regex:/^[^\x00-\x1F\x7F]*$/u'],
            // A control character (a quoted local part can escape a line feed) is refused even when the
            // address is otherwise valid: it would break an email header or a calendar invite.
            'email' => ['required', 'string', 'email', 'max:254', fn (string $attribute, mixed $value, Closure $fail) => EmailAddresses::hasControlCharacters(is_string($value) ? $value : '') ? $fail(Bookings::message('email')) : null],
            'phone' => ['nullable', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]+$/', $this->phoneDigits(...)],
            'consent' => ['required', 'boolean', 'accepted'],
            'company' => ['nullable', 'string', 'max:100'],
            'turnstile_token' => ['nullable', 'string', 'max:2048'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.*' => Bookings::message('name'),
            'email.*' => Bookings::message('email'),
            'preferred_date.date_format' => Bookings::message('date_past'),
            'preferred_time.*' => Bookings::message('time'),
            'phone.*' => Bookings::message('phone'),
            'consent.*' => Bookings::message('consent'),
            'service_id.*' => Bookings::message('service'),
        ];
    }

    /** @return array<string, array{description: string, example: mixed}> fixed examples for API documentation */
    public function bodyParameters(): array
    {
        return [
            'idempotency_key' => ['description' => 'A UUID v4 made when the form loads and kept across retries.', 'example' => '3f6c1f9e-2b7a-4c1e-9a55-0d6b8f1e2a10'],
            'service_id' => ['description' => '`consultation`, or the `id` of a bookable service.', 'example' => 'consultation'],
            'preferred_date' => ['description' => 'The location-local date, today or later; null for the next available date.', 'example' => '2026-12-08'],
            'preferred_time' => ['description' => 'One of the location\'s time options, as "14:00" or "2:00 PM".', 'example' => '2:00 PM'],
            'name' => ['description' => 'The visitor\'s name.', 'example' => 'Test Customer'],
            'email' => ['description' => 'Where the reply goes.', 'example' => 'customer@example.test'],
            'phone' => ['description' => 'Optional; 7–15 digits, with a leading +, spaces, brackets or dashes.', 'example' => '+1 555 000 0000'],
            'consent' => ['description' => 'Must be true: the visitor agreed to the consent text.', 'example' => true],
            'company' => ['description' => 'The honeypot: leave it out or empty.', 'example' => ''],
            'turnstile_token' => ['description' => 'The Cloudflare Turnstile token, when Turnstile is set up.', 'example' => null],
        ];
    }

    private function bookableService(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value !== self::CONSULTATION && (! is_string($value) || app(ServiceCatalog::class)->bookable($value) === null)) {
            $fail(Bookings::message('service'));
        }
    }

    private function preferredDate(string $attribute, mixed $value, Closure $fail): void
    {
        $calendar = $this->calendar();

        if (! is_string($value) || $calendar === null) {
            return;
        }

        $today = $calendar->today()->toDateString();
        $last = $calendar->today()->addDays((int) app(Settings::class)->get('booking.max_days_ahead', $calendar->location))->toDateString();

        if ($value < $today) {
            $fail(Bookings::message('date_past'));
        } elseif ($value > $last) {
            $fail(Bookings::message('date_far'));
        } elseif (! $calendar->isOpenOn($value)) {
            $fail(Bookings::message('date_closed'));
        }
    }

    private function offeredTime(string $attribute, mixed $value, Closure $fail): void
    {
        $clock = is_string($value) ? LocationCalendar::clock($value) : null;

        if ($clock === null || ! in_array($clock, $this->calendar()?->timeOptions() ?? [], true)) {
            $fail(Bookings::message('time'));
        }
    }

    private function phoneDigits(string $attribute, mixed $value, Closure $fail): void
    {
        $digits = strlen((string) preg_replace('/\D/', '', (string) $value));

        if ($digits < 7 || $digits > 15) {
            $fail(Bookings::message('phone'));
        }
    }
}
