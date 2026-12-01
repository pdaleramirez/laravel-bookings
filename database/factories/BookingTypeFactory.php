<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Pdaleramirez\LaravelBookings\Models\BookingType;

/** @extends Factory<BookingType> */
class BookingTypeFactory extends Factory
{
    protected $model = BookingType::class;

    public function definition(): array
    {
        return ['name' => 'Standard', 'default_duration_min' => 60, 'is_bookable_online' => true, 'sort_order' => 0];
    }
}
