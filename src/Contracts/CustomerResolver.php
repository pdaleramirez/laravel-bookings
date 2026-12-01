<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Contracts;

use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Models\Customer;

/**
 * The customers a request may belong to. Staff pick a candidate or create a new customer on accept.
 */
interface CustomerResolver
{
    /**
     * The current owner's customers with the same email (case-insensitive) or phone, best match first.
     *
     * @return list<array{customer: Customer, matched_on: 'email_phone'|'email'|'phone'}>
     */
    public function candidates(BookingRequest $request, int $limit = 5): array;

    /** A new customer from the request's name, email and phone. Called inside the accept's transaction. */
    public function create(BookingRequest $request): Customer;
}
