<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Models;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Database\Factories\BookingEventFactory;

/**
 * One step of a request's history: requested, confirmed, declined, rescheduled or cancelled, with
 * the customer email's status. Written once; no updated_at.
 */
class BookingEvent extends Model
{
    /** @use HasFactory<BookingEventFactory> */
    use HasFactory, HasOwner;

    public const UPDATED_AT = null;

    /** `email_status` values. */
    public const EMAIL_STATUSES = ['none', 'queued', 'sent', 'failed'];

    protected $guarded = ['id'];

    public function getTable(): string
    {
        return Bookings::table('booking_events');
    }

    protected function casts(): array
    {
        return [
            'old_starts_at' => 'immutable_datetime',
            'new_starts_at' => 'immutable_datetime',
            'emailed_at' => 'immutable_datetime',
        ];
    }

    /** The note added to the customer's email. */
    public function note(): ?string
    {
        return $this->getAttribute(Bookings::column('note'));
    }

    /** @return BelongsTo<BookingRequest, $this> */
    public function bookingRequest(): BelongsTo
    {
        return $this->belongsTo(Bookings::model('booking_request'), 'booking_request_id');
    }

    /** @return BelongsTo<Booking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Bookings::model('booking'), Bookings::column('booking'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(Bookings::model('user'), 'user_id');
    }

    protected static function newFactory(): Factory
    {
        return BookingEventFactory::new();
    }
}
