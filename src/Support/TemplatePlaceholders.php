<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

/**
 * Which placeholders an email's subject or body may use: those its key offers (DefaultTemplates), by the
 * host's name or the package's. Saved templates and the shipped defaults pass the same check.
 */
final class TemplatePlaceholders
{
    /**
     * The first {name} in $value (a subject, or a Tiptap document) that the email $key doesn't offer, or null.
     */
    public static function unavailable(string $key, mixed $value): ?string
    {
        $aliases = Placeholders::aliases();
        $offered = [];

        foreach (DefaultTemplates::placeholders($key) as $shown) {
            $offered[$shown] = true;
            $offered[$aliases[$shown] ?? $shown] = true;
        }

        preg_match_all('/\{([A-Za-z0-9_]+)\}/', implode("\n", self::texts($value)), $found);

        foreach ($found[1] as $name) {
            if (! isset($offered[$name])) {
                return '{'.$name.'}';
            }
        }

        return null;
    }

    /** @return list<string> the subject, or every text node of a Tiptap document */
    private static function texts(mixed $value): array
    {
        if (is_string($value)) {
            return [$value];
        }

        if (! is_array($value)) {
            return [];
        }

        $texts = isset($value['text']) && is_string($value['text']) ? [$value['text']] : [];

        // A malformed document (content that isn't a list) has no text here; the rich text rule refuses it.
        foreach (is_array($value['content'] ?? null) ? $value['content'] : [] as $node) {
            if (is_array($node)) {
                array_push($texts, ...self::texts($node));
            }
        }

        return $texts;
    }
}
