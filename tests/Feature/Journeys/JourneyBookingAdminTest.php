<?php

namespace Tests\Feature\Journeys;

use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyReviewStatus;
use App\Filament\Resources\DriverResource;
use App\Filament\Resources\JourneyBookingResource\Pages\CreateJourneyBooking;
use App\Filament\Resources\JourneyBookingResource\Pages\ListJourneyBookings;
use App\Filament\Resources\JourneyBookingResource\Pages\ViewJourneyBooking;
use App\Filament\Resources\JourneyReviewResource\Pages\ListJourneyReviews;
use App\Filament\Resources\TourGuideResource\Pages\CreateTourGuide;
use App\Models\Driver;
use App\Models\JourneyBooking;
use App\Models\JourneyReview;
use App\Models\TourGuide;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * The journey screens in the admin panel: that they render, that the
 * buttons reach the domain actions rather than bypassing them, and that
 * the permission family really gates the money.
 *
 * The rules themselves are covered by the lifecycle, finance and review
 * tests. What matters here is the dashboard's own behaviour.
 */
class JourneyBookingAdminTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_the_booking_list_and_record_pages_render(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');
        $booking = JourneyBooking::factory()->confirmed()->create();

        Livewire::test(ListJourneyBookings::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$booking]);

        Livewire::test(ViewJourneyBooking::class, ['record' => $booking->getKey()])
            ->assertOk();
    }

    public function test_an_administrator_can_take_a_booking_over_the_phone(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');
        $journey = $this->publishedJourney('3200.00');

        Livewire::test(CreateJourneyBooking::class)
            ->fillForm([
                'journey_id' => $journey->getKey(),
                'travel_date' => now()->addDays(12)->toDateString(),
                // Asked explicitly on the phone, as on the website. The
                // party size does not answer it.
                'booking_type' => 'private',
                'adults_count' => 2,
                'children' => [['age' => 8]],
                'full_name' => 'Called In',
                'phone_country_code' => '+20',
                'phone_number' => '1012345678',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $booking = JourneyBooking::query()->latest('id')->firstOrFail();

        // The same pricing a guest's request would have been given: three
        // travellers in a private car at $162 each, half for the child.
        $this->assertSame(JourneyBooking::SOURCE_ADMIN, $booking->source);
        $this->assertSame('405.00', $booking->original_price_amount);
        $this->assertSame(JourneyBookingStatus::Pending, $booking->status);
    }

    public function test_the_confirm_button_runs_the_domain_action(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');
        $booking = JourneyBooking::factory()->readyToConfirm()->create();

        Livewire::test(ViewJourneyBooking::class, ['record' => $booking->getKey()])
            ->callAction('confirmJourneyBooking');

        $booking->refresh();
        $this->assertSame(JourneyBookingStatus::Confirmed, $booking->status);
        // Confirming still pays nobody.
        $this->assertNull($booking->tour_guide_paid_at);
    }

    public function test_the_guide_payment_button_records_one_payment_and_then_disappears(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');
        $booking = JourneyBooking::factory()->confirmed()->create(['tour_guide_fee_amount' => '600.00']);

        Livewire::test(ViewJourneyBooking::class, ['record' => $booking->getKey()])
            ->callAction('payTourGuide', ['paid_at' => now()->toDateTimeString()])
            ->assertHasNoActionErrors();

        $this->assertTrue($booking->refresh()->isTourGuidePaid());

        Livewire::test(ViewJourneyBooking::class, ['record' => $booking->getKey()])
            ->assertActionHidden('payTourGuide');
    }

    public function test_the_financial_section_is_hidden_without_its_own_permission(): void
    {
        $scheduler = $this->adminWith('journey_bookings.view');
        $this->actingAs($scheduler, 'admin');

        $booking = JourneyBooking::factory()->confirmed()->create(['final_price_amount' => '8000.00']);

        Livewire::test(ViewJourneyBooking::class, ['record' => $booking->getKey()])
            ->assertOk()
            ->assertDontSee(__('admin.journey_bookings.expected_margin'))
            ->assertActionHidden('payTourGuide');
    }

    public function test_the_review_queue_renders_and_publishes_through_the_action(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');
        $review = JourneyReview::factory()->create();

        Livewire::test(ListJourneyReviews::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$review])
            ->callTableAction('publishReview', $review, ['notes' => 'Reads well.']);

        $this->assertSame(JourneyReviewStatus::Published, $review->refresh()->status);
        // The customer's own words are untouched by publication.
        $this->assertNotNull($review->comment);
    }

    public function test_the_guide_roster_renders_and_creates(): void
    {
        $this->actingAs($this->journeyAdmin([
            'tour_guides.view',
            'tour_guides.create',
            'tour_guides.update',
        ]), 'admin');

        Livewire::test(CreateTourGuide::class)
            ->fillForm([
                'name' => 'Mahmoud A.',
                'phone_number' => '+201000000000',
                'languages' => ['en', 'fr'],
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $guide = TourGuide::query()->latest('id')->firstOrFail();
        $this->assertTrue($guide->speaks('fr'));
    }

    public function test_a_drivers_statement_shows_their_journeys_beside_their_transfers(): void
    {
        $this->actingAs($this->journeyAdmin([
            'journey_bookings.view',
            'journey_finance.view',
            // Reading a driver's account is the transport module's own
            // permission pair: the roster, and the books.
            'drivers.view',
            'driver_settlements.view',
            'transportation_bookings.view',
        ]), 'admin');

        $driver = Driver::factory()->create();
        $booking = JourneyBooking::factory()->completed()->create([
            'driver_id' => $driver->getKey(),
            'completed_driver_id' => $driver->getKey(),
            'final_price_amount' => '8000.00',
            'driver_compensation_earned_amount' => '400.00',
            'completed_at' => now()->subDay(),
        ]);

        // Requested as a page rather than mounted as a component: the
        // statement is a Filament panel page, and it is the rendered page
        // the office actually reads.
        $this->get(DriverResource::getUrl('statements', [
            'record' => $driver->getKey(),
            'year' => (int) now()->format('Y'),
            'month' => (int) now()->format('n'),
        ]))
            ->assertOk()
            // The journey's own line, and the split that shows where the
            // month's earnings came from.
            ->assertSee($booking->reference)
            ->assertSee(__('admin.journey_finance.statement_journey_earnings'))
            ->assertSee(__('admin.journey_finance.statement_transportation_earnings'));
    }

    public function test_the_review_link_and_its_qr_code_are_offered_once_confirmed(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');

        $pending = JourneyBooking::factory()->create();
        Livewire::test(ViewJourneyBooking::class, ['record' => $pending->getKey()])
            ->assertActionHidden('downloadReviewQr');

        $confirmed = JourneyBooking::factory()->confirmed()->create();
        Livewire::test(ViewJourneyBooking::class, ['record' => $confirmed->getKey()])
            ->assertActionVisible('downloadReviewQr')
            ->assertActionVisible('shareReviewOnWhatsapp');

        // The link points at the public site's review page, and the token
        // is the whole of its path — the row id is never the identifier.
        $this->assertSame(
            '/journey-review/'.$confirmed->review_token,
            parse_url($confirmed->reviewUrl(), PHP_URL_PATH),
        );
        $this->assertSame(64, strlen($confirmed->review_token));
    }
}
