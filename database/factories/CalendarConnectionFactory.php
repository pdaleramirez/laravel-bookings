<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Pdaleramirez\LaravelBookings\Models\CalendarConnection;

/** @extends Factory<CalendarConnection> */
class CalendarConnectionFactory extends Factory
{
    protected $model = CalendarConnection::class;

    public function definition(): array
    {
        return ['provider' => CalendarConnection::GOOGLE, 'status' => 'disconnected'];
    }
}
