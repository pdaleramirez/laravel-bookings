<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Contracts;

use Pdaleramirez\LaravelBookings\Values\Location;
use Pdaleramirez\LaravelBookings\Values\Sender;

/**
 * The From and Reply-To of the emails about a location's bookings.
 */
interface SenderIdentity
{
    public function for(?Location $location): Sender;
}
