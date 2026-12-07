<?php

namespace Tests\Feature\Admin;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Filament\Resources\ContactMessageResource\Pages\ViewContactMessage;
use App\Filament\Resources\DriverResource\Pages\ViewDriver;
use App\Filament\Resources\JourneyBookingResource\Pages\ViewJourneyBooking;
use App\Filament\Resources\JourneyDepartureResource\Pages\ViewJourneyDeparture;
use App\Filament\Resources\JourneyReviewResource\Pages\ViewJourneyReview;
use App\Filament\Resources\TourGuideResource\Pages\ViewTourGuide;
use App\Filament\Resources\TransportationBookingResource\Pages\ViewTransportationBooking;
use App\Models\Admin;
use App\Models\ContactMessage;
use App\Models\Driver;
use App\Models\JourneyBooking;
use App\Models\JourneyCustomerCollection;
use App\Models\JourneyReview;
use App\Models\TourGuide;
use App\Models\TransportationBooking;
use Database\Seeders\RolesPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DetailsPresentationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    /** @return array<string, array{class-string, class-string, string, array<int, string>, string}> */
    public static function detailsPages(): array
    {
        $pages = [
            'journey booking' => [ViewJourneyBooking::class, JourneyBooking::class, 'customer_full_name', ['overview', 'people', 'financials', 'history']],
            'transportation booking' => [ViewTransportationBooking::class, TransportationBooking::class, 'customer_full_name', ['booking', 'route_passengers', 'driver', 'financials', 'history']],
            'driver' => [ViewDriver::class, Driver::class, 'name', ['overview']],
            'guide' => [ViewTourGuide::class, TourGuide::class, 'name', ['profile']],
            'review' => [ViewJourneyReview::class, JourneyReview::class, 'display_name', ['review', 'moderation']],
            'contact' => [ViewContactMessage::class, ContactMessage::class, 'name', []],
        ];
        $cases = [];

        foreach (['ar', 'en'] as $locale) {
            foreach ($pages as $name => $page) {
                $cases[$name.' '.$locale] = [...$page, $locale];
            }
        }

        return $cases;
    }

    /** @param array<int, string> $tabKeys */
    #[DataProvider('detailsPages')]
    public function test_details_render_populated_records_in_both_languages(string $page, string $model, string $nameField, array $tabKeys, string $locale): void
    {
        app()->setLocale($locale);
        $admin = Admin::factory()->create(['status' => AccountStatus::Active, 'type' => AdminType::SuperAdmin]);
        $admin->assignRole('super_admin');
        $record = $model::factory()->create([$nameField => 'رحلة Example Guest']);

        $rendered = Livewire::actingAs($admin, 'admin')
            ->test($page, ['record' => $record->getKey()])
            ->assertOk()
            ->assertSee('رحلة Example Guest');

        foreach ($tabKeys as $tabKey) {
            $rendered->assertSee(__('admin.view_tabs.'.$tabKey));
        }
    }

    public function test_financial_activity_displays_signed_usd_amounts_and_dates_in_order(): void
    {
        app()->setLocale('ar');
        $admin = Admin::factory()->create(['status' => AccountStatus::Active, 'type' => AdminType::SuperAdmin]);
        $admin->assignRole('super_admin');
        $booking = JourneyBooking::factory()->completed()
            ->onCompletedDeparture()
            ->create([
                'original_price_amount' => '1000.00',
                'final_price_amount' => '900.00',
            ]);
        $departure = $booking->departure;
        $departure->forceFill([
            'agreed_guide_fee_egp' => '75.00',
            'tour_guide_paid_egp' => '75.00',
            'tour_guide_paid_at' => '2026-10-02 10:00:00',
        ])->save();
        JourneyCustomerCollection::factory()->create([
            'journey_booking_id' => $booking->getKey(),
            'driver_id' => $departure->completed_driver_id,
            'amount' => '900.00',
            'collected_at' => '2026-10-03 11:00:00',
        ]);

        // The customer's own page shows the customer's money: the discount
        // they were given and the cash they handed over.
        Livewire::actingAs($admin, 'admin')
            ->test(ViewJourneyBooking::class, ['record' => $booking->getKey()])
            ->assertOk()
            ->assertSee('-$100.00')
            ->assertSeeInOrder(['2026-10-03 11:00', '+$900.00'])
            // And NOT the guide's fee, which is the whole day's and would
            // read as this one customer's cost.
            ->assertDontSee('-$75.00');

        // The fee is on the operation that owes it.
        Livewire::actingAs($admin, 'admin')
            ->test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->assertOk()
            ->assertSee(__('admin.journey_departures.operational_obligations'));
    }

    public function test_completed_driver_is_only_repeated_when_the_assignment_differs(): void
    {
        $admin = Admin::factory()->create(['status' => AccountStatus::Active, 'type' => AdminType::SuperAdmin]);
        $admin->assignRole('super_admin');
        $driver = Driver::factory()->create();
        $booking = JourneyBooking::factory()->completed()
            ->onCompletedDeparture(driver: $driver)
            ->create();

        Livewire::actingAs($admin, 'admin')
            ->test(ViewJourneyBooking::class, ['record' => $booking->getKey()])
            ->assertOk()
            ->assertDontSee(__('admin.journey_bookings.completed_driver'));

        // Reassigning the OPERATION after it ran: the page now has to show
        // both, because the person who drove it is not the person listed.
        $booking->departure->forceFill([
            'driver_id' => Driver::factory()->create(['name' => 'New assigned driver'])->getKey(),
        ])->save();

        Livewire::test(ViewJourneyBooking::class, ['record' => $booking->getKey()])
            ->assertOk()
            ->assertSee(__('admin.journey_bookings.completed_driver'))
            ->assertSee('New assigned driver')
            ->assertSee($driver->name);
    }

    public function test_a_dispatcher_cannot_open_the_financial_or_unavailable_review_tabs(): void
    {
        app()->setLocale('en');
        $admin = Admin::factory()->create(['status' => AccountStatus::Active, 'type' => AdminType::Admin]);
        $admin->givePermissionTo('journey_bookings.view');
        $booking = JourneyBooking::factory()->create();

        Livewire::withQueryParams(['details-tab' => 'financials'])
            ->actingAs($admin, 'admin')
            ->test(ViewJourneyBooking::class, ['record' => $booking->getKey()])
            ->assertOk()
            ->assertSee($booking->reference)
            ->assertSee('Pending')
            ->assertDontSee(__('admin.view_tabs.financials'))
            ->assertDontSee(__('admin.view_tabs.review_qr'))
            ->assertDontSee(__('admin.journey_bookings.section_financials'))
            // The guide payment is not offered from a customer's page at all
            // any more, by whoever is looking at it.
            ->assertActionDoesNotExist('payTourGuide');
    }
}
