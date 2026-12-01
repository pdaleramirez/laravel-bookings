<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A Tiptap (ProseMirror) document with an allow-list of nodes and marks, and some text: paragraphs,
 * headings 2–4, lists and hard breaks; bold, italic and links with a safe scheme.
 */
final class TiptapDocument implements ValidationRule
{
    private const BLOCKS = ['paragraph', 'heading', 'bulletList', 'orderedList', 'listItem'];

    private const MARKS = ['bold', 'italic', 'link'];

    private const SCHEMES = ['http', 'https', 'mailto'];

    private const MAX_DEPTH = 12;

    private const MAX_NODES = 2000;

    private int $nodes = 0;

    private bool $text = false;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $this->nodes = 0;
        $this->text = false;

        $valid = is_array($value)
            && ($value['type'] ?? null) === 'doc'
            && is_array($value['content'] ?? [])
            && $this->children($value['content'] ?? [], 1);

        if (! $valid) {
            $fail(__('bookings::messages.rich_text_invalid'));
        } elseif (! $this->text) {
            $fail(__('bookings::messages.rich_text_empty'));
        }
    }

    /** @param array<mixed> $children */
    private function children(array $children, int $depth): bool
    {
        if ($depth > self::MAX_DEPTH || ! array_is_list($children)) {
            return false;
        }

        foreach ($children as $node) {
            if (! is_array($node) || ++$this->nodes > self::MAX_NODES || ! $this->node($node, $depth)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $node */
    private function node(array $node, int $depth): bool
    {
        $type = $node['type'] ?? null;

        if ($type === 'text') {
            if (! is_string($node['text'] ?? null) || ! $this->marks($node['marks'] ?? [])) {
                return false;
            }

            $this->text = $this->text || trim($node['text']) !== '';

            return true;
        }

        if ($type === 'hardBreak') {
            return true;
        }

        if (! in_array($type, self::BLOCKS, true)) {
            return false;
        }

        if ($type === 'heading' && ! in_array($node['attrs']['level'] ?? null, [2, 3, 4], true)) {
            return false;
        }

        return is_array($node['content'] ?? []) && $this->children($node['content'] ?? [], $depth + 1);
    }

    private function marks(mixed $marks): bool
    {
        if (! is_array($marks) || ! array_is_list($marks)) {
            return false;
        }

        foreach ($marks as $mark) {
            $type = is_array($mark) ? ($mark['type'] ?? null) : null;

            if (! in_array($type, self::MARKS, true)) {
                return false;
            }

            if ($type === 'link') {
                $scheme = strtolower((string) parse_url((string) ($mark['attrs']['href'] ?? ''), PHP_URL_SCHEME));

                if (! in_array($scheme, self::SCHEMES, true)) {
                    return false;
                }
            }
        }

        return true;
    }
}
