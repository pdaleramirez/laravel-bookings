<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Models;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Database\Factories\BookingTypeFactory;

/** A kind of booking, with a default length. */
class BookingType extends Model
{
    /** @use HasFactory<BookingTypeFactory> */
    use HasFactory, HasOwner;

    protected $guarded = ['id'];

    public function getTable(): string
    {
        return Bookings::table('booking_types');
    }

    protected function casts(): array
    {
        return ['is_bookable_online' => 'boolean', 'default_duration_min' => 'integer', 'sort_order' => 'integer'];
    }

    protected static function newFactory(): Factory
    {
        return BookingTypeFactory::new();
    }
}
