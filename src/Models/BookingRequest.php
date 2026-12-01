<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Database\Factories\BookingRequestFactory;

/**
 * A visitor's booking request. `status` is the stored request status (pending | accepted |
 * declined); the status staff see comes from Support\BookingStatus. Addressed by its ULID in the API.
 */
class BookingRequest extends Model
{
    /** @use HasFactory<BookingRequestFactory> */
    use HasFactory, HasOwner, HasUlids, SoftDeletes;

    public const PENDING = 'pending';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    protected $guarded = ['id', 'ulid'];

    protected $hidden = ['ip_hash', 'user_agent', 'idempotency_key'];

    public function getTable(): string
    {
        return Bookings::table('booking_requests');
    }

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    protected function casts(): array
    {
        return [
            'preferred_date' => 'date:Y-m-d',
            'consented_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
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

    /** @return BelongsTo<Booking, $this> the booking this request became, once accepted */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Bookings::model('booking'), Bookings::column('booking'));
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(Bookings::model('user'), 'decided_by');
    }

    /** @return HasMany<BookingEvent, $this> the history */
    public function events(): HasMany
    {
        return $this->hasMany(Bookings::model('booking_event'), 'booking_request_id');
    }

    /** @return HasOne<BookingEvent, $this> the newest history row (its email status is the request's) */
    public function latestEvent(): HasOne
    {
        return $this->hasOne(Bookings::model('booking_event'), 'booking_request_id')->latestOfMany('id');
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Bookings::model('message'), 'booking_request_id');
    }

    protected static function newFactory(): Factory
    {
        return BookingRequestFactory::new();
    }
}
