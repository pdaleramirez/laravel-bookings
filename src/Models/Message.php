<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Models;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Database\Factories\MessageFactory;

/** One email in the communication log. */
class Message extends Model
{
    /** @use HasFactory<MessageFactory> */
    use HasFactory, HasOwner;

    protected $guarded = ['id'];

    public function getTable(): string
    {
        return Bookings::table('messages');
    }

    protected function casts(): array
    {
        return ['sent_at' => 'immutable_datetime'];
    }

    protected static function newFactory(): Factory
    {
        return MessageFactory::new();
    }
}
