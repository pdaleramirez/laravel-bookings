<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Contracts\RichText;
use Pdaleramirez\LaravelBookings\Support\DefaultTemplates;
use Pdaleramirez\LaravelBookings\Support\TemplatePlaceholders;

/**
 * Edit, reset or test-send a customer email. The template is named by `key` in the body: keys exist for
 * every owner, so they aren't IDs in the path. A PUT also takes the subject and a rich text body.
 */
final class EmailTemplateRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'key' => ['required', 'string', Rule::in(DefaultTemplates::keys())],
            ...($this->isMethod('PUT') ? [
                'subject' => ['required', 'string', 'max:200', $this->offeredPlaceholders(...)],
                'body' => ['bail', 'required', 'array', app(RichText::class)->rule(), $this->offeredPlaceholders(...)],
            ] : []),
        ];
    }

    /** Every {name} must be one the email offers, by the host's name or the package's. */
    private function offeredPlaceholders(string $attribute, mixed $value, Closure $fail): void
    {
        $key = $this->input('key');

        if (! is_string($key) || ! in_array($key, DefaultTemplates::keys(), true)) {
            return;
        }

        if (($name = TemplatePlaceholders::unavailable($key, $value)) !== null) {
            $fail((string) __('bookings::messages.placeholder', ['name' => $name]));
        }
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['key.in' => Bookings::message('template_key')];
    }

    /** @return array<string, array{description: string, example: mixed}> fixed examples for API documentation */
    public function bodyParameters(): array
    {
        return [
            'key' => ['description' => 'Which email: `booking.received`, `booking.confirmed`, `booking.declined`, `booking.rescheduled` or `booking.cancelled`.', 'example' => 'booking.confirmed'],
            'subject' => ['description' => 'PUT only: 1–200 characters; placeholders such as {booking_time} allowed.', 'example' => 'Your booking is confirmed – {booking_time}'],
            'body' => ['description' => 'PUT only: a Tiptap document (paragraphs, headings 2–4, bold, italic, links, lists) with placeholders such as {customer_name}.', 'example' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hi {customer_name}, see you soon.']]]]]],
        ];
    }
}
