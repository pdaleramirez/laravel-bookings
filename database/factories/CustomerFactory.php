<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Models\Customer;

/** @extends Factory<Customer> */
class CustomerFactory extends Factory
{
    protected $model = Customer::class;

    public function definition(): array
    {
        return [
            Bookings::column('customer_no') => config('bookings.customers.number_prefix', 'CUS').'-'.sprintf('%06d', fake()->unique()->numberBetween(1, 999999)),
            'first_name' => 'Test',
            'last_name' => 'Customer',
            'email' => 'customer@example.test',
            'phone' => '+1 555 000 0000',
        ];
    }
}
