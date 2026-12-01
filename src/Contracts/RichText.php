<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Contracts;

use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Email template bodies: a Tiptap (ProseMirror) JSON document.
 */
interface RichText
{
    /** The rule a template body must pass; it needs some text. */
    public function rule(): ValidationRule;

    /**
     * The document as HTML; text is escaped.
     *
     * @param  array<mixed>  $doc
     */
    public function toHtml(array $doc): string;

    /**
     * The document as plain text.
     *
     * @param  array<mixed>  $doc
     */
    public function toText(array $doc): string;
}
