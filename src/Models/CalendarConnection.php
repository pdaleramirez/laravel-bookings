<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Models;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Database\Factories\CalendarConnectionFactory;

/** A Google Calendar connection. The refresh token is encrypted with the app key and never serialised. */
class CalendarConnection extends Model
{
    /** @use HasFactory<CalendarConnectionFactory> */
    use HasFactory, HasOwner;

    public const GOOGLE = 'google';

    protected $guarded = ['id'];

    protected $hidden = ['refresh_token'];

    public function getTable(): string
    {
        return Bookings::table('calendar_connections');
    }

    protected function casts(): array
    {
        return ['refresh_token' => 'encrypted', 'connected_at' => 'immutable_datetime'];
    }

    public function connectedBy(): BelongsTo
    {
        return $this->belongsTo(Bookings::model('user'), 'connected_by');
    }

    protected static function newFactory(): Factory
    {
        return CalendarConnectionFactory::new();
    }
}
