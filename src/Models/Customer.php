<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Database\Factories\CustomerFactory;

/** A customer: who a booking is for. */
class Customer extends Model
{
    /** @use HasFactory<CustomerFactory> */
    use HasFactory, HasOwner, HasUlids, SoftDeletes;

    protected $guarded = ['id', 'ulid'];

    public function getTable(): string
    {
        return Bookings::table('customers');
    }

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    /** The customer number, e.g. CUS-000001. */
    public function number(): ?string
    {
        return $this->getAttribute(Bookings::column('customer_no'));
    }

    public function fullName(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }

    protected static function newFactory(): Factory
    {
        return CustomerFactory::new();
    }
}
