<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\DriverResource\Pages\ListDrivers;
use App\Filament\Resources\JourneyBookingResource\Pages\ListJourneyBookings;
use App\Filament\Resources\TourGuideResource\Pages\ListTourGuides;
use App\Filament\Resources\TransportationBookingResource\Pages\ListTransportationBookings;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\JourneyBooking;
use App\Models\TourGuide;
use App\Models\TransportationBooking;
use Database\Seeders\RolesPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DefaultTableSortingTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{class-string, class-string, string, string, string}> */
    public static function newestFirstTables(): array
    {
        return [
            'drivers' => [Driver::class, ListDrivers::class, 'name', 'A-older', 'Z-newer'],
            'tour guides' => [TourGuide::class, ListTourGuides::class, 'name', 'A-older', 'Z-newer'],
            'journey bookings' => [JourneyBooking::class, ListJourneyBookings::class, 'travel_date', '2027-01-01', '2027-02-01'],
            'transportation bookings' => [TransportationBooking::class, ListTransportationBookings::class, 'pickup_at', '2027-01-01 10:00:00', '2027-02-01 10:00:00'],
        ];
    }

    #[DataProvider('newestFirstTables')]
    public function test_newest_records_appear_first_and_manual_sorting_still_works(string $modelClass, string $listClass, string $sortColumn, string $olderValue, string $newerValue): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $admin = Admin::factory()->superAdmin()->create();
        $admin->assignRole('super_admin');
        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $older = $modelClass::factory()->create(['created_at' => '2026-01-01 10:00:00', $sortColumn => $olderValue]);
        $newer = $modelClass::factory()->create(['created_at' => '2026-02-01 10:00:00', $sortColumn => $newerValue]);

        Livewire::test($listClass)
            ->assertOk()
            ->assertCanSeeTableRecords([$newer, $older], inOrder: true)
            ->sortTable($sortColumn, 'asc')
            ->assertCanSeeTableRecords([$older, $newer], inOrder: true);
    }
}
