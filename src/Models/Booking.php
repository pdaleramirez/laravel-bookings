<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Database\Factories\BookingFactory;

/**
 * A scheduled booking: a customer at a location from `starts_at` to `ends_at` (UTC). Written as
 * `confirmed` or `cancelled`.
 */
class Booking extends Model
{
    /** @use HasFactory<BookingFactory> */
    use HasFactory, HasOwner, HasUlids, SoftDeletes;

    public const CONFIRMED = 'confirmed';

    public const CANCELLED = 'cancelled';

    /** `google_sync_status` values. */
    public const SYNC_STATUSES = ['off', 'pending', 'ok', 'failed'];

    protected $guarded = ['id', 'ulid'];

    public function getTable(): string
    {
        return Bookings::table('bookings');
    }

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'google_synced_at' => 'immutable_datetime',
            'ics_sequence' => 'integer',
        ];
    }

    public function locationKey(): int|string|null
    {
        return $this->getAttribute(Bookings::column('location'));
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Bookings::model('customer'), Bookings::column('customer'));
    }

    /** @return BelongsTo<BookingType, $this> */
    public function bookingType(): BelongsTo
    {
        return $this->belongsTo(Bookings::model('booking_type'), Bookings::column('booking_type'));
    }

    /** @return HasOne<BookingRequest, $this> the request this booking was accepted from, if any */
    public function bookingRequest(): HasOne
    {
        return $this->hasOne(Bookings::model('booking_request'), Bookings::column('booking'));
    }

    public function lengthMinutes(): int
    {
        return (int) $this->starts_at->diffInMinutes($this->ends_at);
    }

    protected static function newFactory(): Factory
    {
        return BookingFactory::new();
    }
}
