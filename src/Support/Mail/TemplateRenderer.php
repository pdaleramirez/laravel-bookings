<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support\Mail;

use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Contracts\RichText;
use Pdaleramirez\LaravelBookings\Support\DefaultTemplates;
use Pdaleramirez\LaravelBookings\Support\Placeholders;

/**
 * A customer email: the owner's saved template for the key, else the default wording, with the
 * placeholders (or the host's aliases) filled as text, and an optional staff note after the body.
 */
final class TemplateRenderer
{
    public function __construct(private readonly RichText $richText) {}

    /** @param array<string, string> $values placeholder values by the package's names */
    public function render(string $key, array $values, ?string $note = null): RenderedEmail
    {
        $saved = Bookings::model('email_template')::query()->where('key', $key)->where('is_active', true)->first();
        $subject = (string) ($saved?->subject ?? DefaultTemplates::subject($key));
        $body = is_array($saved?->body) ? $saved->body : DefaultTemplates::body($key);

        $doc = $this->fill($body, $values);
        $html = $this->richText->toHtml($doc);
        $text = $this->richText->toText($doc);

        if (filled($note)) {
            $heading = __('bookings::mail.note_heading');
            $html .= '<p><strong>'.e($heading).'</strong><br>'.nl2br(e((string) $note), false).'</p>';
            $text = rtrim($text)."\n\n".$heading."\n".trim((string) $note);
        }

        return new RenderedEmail(trim(Placeholders::fill($subject, $values)), $html, $text);
    }

    /**
     * The document with each text node's placeholders filled; the renderer escapes the text.
     *
     * @param  array<mixed>  $node
     * @param  array<string, string>  $values
     * @return array<mixed>
     */
    private function fill(array $node, array $values): array
    {
        if (($node['type'] ?? null) === 'text' && is_string($node['text'] ?? null)) {
            $node['text'] = Placeholders::fill($node['text'], $values);
        }

        if (is_array($node['content'] ?? null)) {
            $node['content'] = array_map(fn ($child) => is_array($child) ? $this->fill($child, $values) : $child, $node['content']);
        }

        return $node;
    }
}
