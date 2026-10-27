<?php

namespace App\Filament\Resources\TransportationBookingResource\Pages;

use App\Filament\Resources\TransportationBookingResource;
use Filament\Resources\Pages\ListRecords;

/**
 * No create action: bookings arrive through the public endpoint, and the
 * resource has no create page to send one to.
 */
class ListTransportationBookings extends ListRecords
{
    protected static string $resource = TransportationBookingResource::class;
}
