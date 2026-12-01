<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Models;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Database\Factories\EmailTemplateFactory;

/** An edited customer email. A key without a row uses the default wording. */
class EmailTemplate extends Model
{
    /** @use HasFactory<EmailTemplateFactory> */
    use HasFactory, HasOwner;

    protected $guarded = ['id'];

    public function getTable(): string
    {
        return Bookings::table('email_templates');
    }

    protected function casts(): array
    {
        return ['body' => 'array', 'is_active' => 'boolean'];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(Bookings::model('user'), 'updated_by');
    }

    protected static function newFactory(): Factory
    {
        return EmailTemplateFactory::new();
    }
}
