<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Pdaleramirez\LaravelBookings\Contracts\UserPresenter;
use Pdaleramirez\LaravelBookings\Models\EmailTemplate;
use Pdaleramirez\LaravelBookings\Support\DefaultTemplates;

/**
 * A customer email for the templates screen: a saved EmailTemplate, or the key alone when the default
 * wording is in use.
 */
final class EmailTemplateResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $template = $this->resource instanceof EmailTemplate ? $this->resource : null;
        $key = $template?->key ?? (string) $this->resource;

        return [
            'key' => $key,
            'label' => DefaultTemplates::label($key),
            'subject' => $template?->subject ?? DefaultTemplates::subject($key),
            'body' => $template?->body ?? DefaultTemplates::body($key),
            'placeholders' => DefaultTemplates::placeholders($key),
            'is_default' => $template === null,
            'updated_at' => $template?->updated_at?->toIso8601ZuluString(),
            'updated_by' => app(UserPresenter::class)->present($template?->updatedBy),
        ];
    }
}
