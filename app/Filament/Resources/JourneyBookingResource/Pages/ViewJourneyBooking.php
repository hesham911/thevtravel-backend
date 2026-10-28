<?php

namespace App\Filament\Resources\JourneyBookingResource\Pages;

use App\Filament\Resources\JourneyBookingResource;
use App\Filament\Resources\JourneyBookingResource\Actions\JourneyBookingActions;
use Filament\Resources\Pages\ViewRecord;

/**
 * One booking, with every decision still open to it in the header.
 *
 * The buttons are the same definitions the table row uses, so the two can
 * never offer different rules, and each one hides itself when the
 * administrator may not use it or the booking is past the point where it
 * applies.
 */
class ViewJourneyBooking extends ViewRecord
{
    protected static string $resource = JourneyBookingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            JourneyBookingActions::agreePrice(),
            JourneyBookingActions::changeTravelDate(),
            JourneyBookingActions::assignDriver(),
            JourneyBookingActions::assignTourGuide(),
            JourneyBookingActions::confirm(),
            JourneyBookingActions::payTourGuide(),
            JourneyBookingActions::recordCollection(),
            JourneyBookingActions::complete(),
            JourneyBookingActions::managePhotos(),
            JourneyBookingActions::shareOnWhatsapp(),
            JourneyBookingActions::downloadQrCode(),
            JourneyBookingActions::cancel(),
        ];
    }
}
