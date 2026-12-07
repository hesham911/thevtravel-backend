<?php

namespace Tests\Feature\Journeys;

use App\Enums\ContentStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Filament\Resources\JourneyBookingResource\Pages\CreateJourneyBooking;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Services\Journeys\JourneyBookingPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * The price, while the booking is still being taken.
 *
 * The audit's finding was that the by-hand booking form showed no price at
 * all until the record was saved — so the only way to answer "how much is
 * it?" on the telephone was to create a commercial record and read it.
 *
 * The risk in fixing that is a second authority on price. These tests exist
 * to make sure there isn't one: what the panel shows and what the action
 * stores must be the same calculation, an unavailable price must be said
 * rather than invented, and no figure from this screen may reach the
 * database.
 */
class AdminBookingLiveQuotationTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function form(Journey $journey, array $overrides = []): array
    {
        return [
            'journey_id' => $journey->getKey(),
            'travel_date' => now()->addDays(12)->toDateString(),
            'booking_type' => 'private',
            'adults_count' => 2,
            'children' => [['age' => 8]],
            'full_name' => 'Called In',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            ...$overrides,
        ];
    }

    /** The figure is on the screen before anything is saved. */
    public function test_the_quotation_appears_once_the_required_inputs_are_present(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');
        $journey = $this->publishedJourney();

        Livewire::test(CreateJourneyBooking::class)
            ->fillForm($this->form($journey))
            ->assertSee('405.00')
            ->assertDontSee('admin.journey_bookings.quotation_total');

        $this->assertSame(0, JourneyBooking::query()->count(), 'Quoting creates nothing.');
    }

    /** The journey, the type, the party and the date are all read back. */
    public function test_the_quotation_restates_what_is_being_quoted(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');
        $journey = Journey::factory()->withOperatingCosts()->create([
            'status' => ContentStatus::Published,
            'title' => ['en' => 'Luxor Day Trip from Hurghada'],
        ]);
        $this->configureExchangeRate();

        Livewire::test(CreateJourneyBooking::class)
            ->fillForm($this->form($journey))
            // The journey by its title, never its slug.
            ->assertSee('Luxor Day Trip from Hurghada')
            ->assertSee(__('admin.journey_pricing.booking_type_private'))
            ->assertSee(__('admin.journey_bookings.party_composition', [
                'adults' => 2,
                'children' => 1,
                'travellers' => 3,
            ]));
    }

    /**
     * The travel date is written in the language the panel is set to.
     *
     * It used to come out of toFormattedDateString(), which is English
     * whatever the locale is — so an Arabic quotation read "Jan 20, 2027"
     * beside its Arabic labels.
     */
    public function test_the_quoted_travel_date_follows_the_panel_language(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');
        $journey = $this->publishedJourney();
        $date = Carbon::parse('2027-01-20');

        app()->setLocale('ar');

        Livewire::test(CreateJourneyBooking::class)
            ->fillForm($this->form($journey, ['travel_date' => $date->toDateString()]))
            ->assertSee($date->locale('ar')->translatedFormat('M j, Y'))
            ->assertDontSee($date->locale('en')->translatedFormat('M j, Y'));
    }

    /** Nothing is claimed before there is anything to claim. */
    public function test_an_empty_form_asks_for_the_inputs_rather_than_refusing(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');

        Livewire::test(CreateJourneyBooking::class)
            ->assertSee(__('admin.journey_bookings.quotation_incomplete'))
            ->assertDontSee(__('admin.journey_bookings.quotation_unavailable'));
    }

    /**
     * THE rule of this section. The panel and the stored booking are the
     * same calculation, not two that happen to agree.
     */
    public function test_the_quoted_total_is_the_total_that_is_stored(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');
        $journey = $this->publishedJourney();
        $data = $this->form($journey);

        $quote = app(JourneyBookingPricing::class)->quote(
            $journey,
            Carbon::parse($data['travel_date']),
            2,
            [['age' => 8]],
            JourneyBookingType::Private,
            [],
        );

        Livewire::test(CreateJourneyBooking::class)
            ->fillForm($data)
            ->assertSee($quote->total)
            ->call('create')
            ->assertHasNoFormErrors();

        $booking = JourneyBooking::query()->latest('id')->firstOrFail();

        $this->assertSame($quote->total, $booking->original_price_amount);
    }

    /** Child pricing is shown as the approved policy applies it. */
    public function test_the_child_fare_is_shown_at_half_the_adult_price(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');
        $journey = $this->publishedJourney();

        $component = Livewire::test(CreateJourneyBooking::class)
            ->fillForm($this->form($journey));

        // Three travellers in a private car at $162 each; the eight-year-old
        // pays half, which is the approved policy and is unchanged here.
        $component->assertSee('162.00')->assertSee('81.00')->assertSee('405.00');
    }

    /** An infant travels free, and is shown as free rather than omitted. */
    public function test_an_infant_is_priced_at_nothing_rather_than_left_out(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');
        $journey = $this->publishedJourney();

        Livewire::test(CreateJourneyBooking::class)
            ->fillForm($this->form($journey, ['children' => [['age' => 2]]]))
            ->assertSee(__('admin.age_bands.infant'))
            ->assertSee('0.00');
    }

    /**
     * A journey nobody has priced says why, in the service's own words. Not
     * zero: a zero is a free journey.
     */
    public function test_an_unpriceable_journey_gives_the_actual_reason(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');
        $journey = $this->unconfiguredJourney();

        Livewire::test(CreateJourneyBooking::class)
            ->fillForm($this->form($journey))
            ->assertSee(__('admin.journey_bookings.quotation_unavailable'))
            ->assertDontSee(__('admin.journey_bookings.quotation_total'));
    }

    /** A party the type cannot be sold to is refused with the party rule. */
    public function test_a_party_that_does_not_suit_the_type_is_refused_with_its_reason(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');
        $journey = $this->publishedJourney();

        Livewire::test(CreateJourneyBooking::class)
            ->fillForm($this->form($journey, ['adults_count' => 6, 'children' => []]))
            ->assertSee(__('admin.journey_bookings.quotation_unavailable'));
    }

    /** Price on request stays price on request, and is named as such. */
    public function test_a_party_above_the_automatically_priced_sizes_is_priced_on_request(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');
        $journey = $this->publishedJourney();

        Livewire::test(CreateJourneyBooking::class)
            ->fillForm($this->form($journey, [
                'booking_type' => 'group',
                'adults_count' => 14,
                'children' => [],
            ]))
            ->assertSee(__('admin.journey_bookings.quotation_on_request'))
            ->assertDontSee(__('admin.journey_bookings.quotation_total'));
    }

    /** A chosen extra is named and charged in the quotation. */
    public function test_a_selected_optional_service_is_shown_and_charged(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');
        $journey = $this->publishedJourney();
        $journey->booking_options = [[
            'key' => 'item_balloonride01',
            'label' => ['en' => 'Hot air balloon'],
            'cost_egp' => '1500.00',
            'selling_price_usd' => '60.00',
            'basis' => 'per_booking',
            'applicability' => 'both',
            'enabled' => true,
        ]];
        $journey->save();

        Livewire::test(CreateJourneyBooking::class)
            ->fillForm($this->form($journey, ['selected_options' => ['item_balloonride01']]))
            ->assertSee('Hot air balloon')
            ->assertSee('60.00')
            ->assertSee('465.00');
    }
}
