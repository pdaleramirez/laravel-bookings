<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Defaults;

use Illuminate\Contracts\Validation\ValidationRule;
use Pdaleramirez\LaravelBookings\Contracts\RichText;
use Pdaleramirez\LaravelBookings\Support\TiptapDocument;

/**
 * Paragraphs, headings 2–4, bold, italic, links (http, https, mailto) and lists: validated, and rendered as
 * HTML (text escaped) or plain text.
 */
final class TiptapRichText implements RichText
{
    public function rule(): ValidationRule
    {
        return new TiptapDocument;
    }

    public function toHtml(array $doc): string
    {
        return $this->html($doc['content'] ?? []);
    }

    public function toText(array $doc): string
    {
        return trim($this->text($doc['content'] ?? [], ''));
    }

    private function html(mixed $nodes): string
    {
        $out = '';

        foreach (is_array($nodes) ? $nodes : [] as $node) {
            if (! is_array($node)) {
                continue;
            }

            $inner = $this->html($node['content'] ?? []);

            $out .= match ($node['type'] ?? null) {
                'paragraph' => "<p>{$inner}</p>",
                'heading' => (fn (int $level) => "<h{$level}>{$inner}</h{$level}>")(in_array($node['attrs']['level'] ?? 2, [2, 3, 4], true) ? $node['attrs']['level'] : 2),
                'bulletList' => "<ul>{$inner}</ul>",
                'orderedList' => "<ol>{$inner}</ol>",
                'listItem' => "<li>{$inner}</li>",
                'hardBreak' => '<br>',
                'text' => $this->marked($node),
                default => '',
            };
        }

        return $out;
    }

    /** @param array<string, mixed> $node */
    private function marked(array $node): string
    {
        $html = e(is_string($node['text'] ?? null) ? $node['text'] : '');

        foreach (is_array($node['marks'] ?? null) ? $node['marks'] : [] as $mark) {
            $html = match (is_array($mark) ? ($mark['type'] ?? null) : null) {
                'bold' => "<strong>{$html}</strong>",
                'italic' => "<em>{$html}</em>",
                'link' => $this->link($mark, $html),
                default => $html,
            };
        }

        return $html;
    }

    /** @param array<string, mixed> $mark */
    private function link(array $mark, string $html): string
    {
        $href = (string) ($mark['attrs']['href'] ?? '');
        $scheme = strtolower((string) parse_url($href, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https', 'mailto'], true) ? '<a href="'.e($href).'">'.$html.'</a>' : $html;
    }

    private function text(mixed $nodes, string $bullet): string
    {
        $out = '';

        foreach (is_array($nodes) ? $nodes : [] as $node) {
            if (! is_array($node)) {
                continue;
            }

            $out .= match ($node['type'] ?? null) {
                'paragraph', 'heading' => $bullet.trim($this->text($node['content'] ?? [], ''))."\n\n",
                'bulletList', 'orderedList' => $this->text($node['content'] ?? [], '- '),
                'listItem' => $this->text($node['content'] ?? [], $bullet),
                'hardBreak' => "\n",
                'text' => is_string($node['text'] ?? null) ? $node['text'] : '',
                default => '',
            };
        }

        return $out;
    }
}
