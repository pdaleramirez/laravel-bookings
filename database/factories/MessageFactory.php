<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Pdaleramirez\LaravelBookings\Models\Message;

/** @extends Factory<Message> */
class MessageFactory extends Factory
{
    protected $model = Message::class;

    public function definition(): array
    {
        return ['channel' => 'email', 'direction' => 'out', 'to' => 'customer@example.test', 'subject' => 'Test', 'status' => 'sent', 'sent_at' => now()];
    }
}
