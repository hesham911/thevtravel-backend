<?php

namespace Tests\Feature\Journeys;

use App\Enums\ContentStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Services\Journeys\JourneyCostPricing;
use App\Services\Journeys\JourneyDepartureCosting;
use App\Services\Journeys\JourneyDepartureReconciliation;
use App\Support\Journeys\JourneyLabel;
use App\Support\Localization\LocalizedText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Journeys\Concerns\ConfiguresJourneyExpenses;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * Reading the panel in the language it is set to.
 *
 * Five audit findings, one theme: the interface was translated and the data
 * in it was not. Journeys appeared as slugs in every selector (F11).
 * Operating-expense names stayed English in the Arabic reconciliation (F8),
 * although the journey stored Arabic names for them. An Arabic comma was
 * hard-coded inside English sentences so the English interface looked
 * corrupted (F13). An unnamed expense row contributed an empty item to
 * those lists, leaving a separator with nothing after it (F22). And the
 * booking form's own type labels exposed a database column width as a
 * commercial limit (F12).
 *
 * The constraint these keep is that nothing historical changes meaning. A
 * snapshotted expense keeps the name it was agreed under; it does not start
 * showing whatever the journey is called today.
 */
class AdminJourneyLabelsAndLocalizationTest extends TestCase
{
    use ConfiguresJourneyExpenses, RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
    }

    // ── F11: journeys by their title ─────────────────────────────────────

    public function test_a_journey_reads_as_its_title_not_its_slug(): void
    {
        $journey = Journey::factory()->create([
            'slug' => 'luxor-day-trip-from-hurghada',
            'title' => ['en' => 'Luxor Day Trip from Hurghada'],
        ]);

        $this->assertSame('Luxor Day Trip from Hurghada', JourneyLabel::for($journey));
    }

    /**
     * An Arabic administrator reads the English title, because Arabic is
     * deliberately not a journey content locale. That stays true here: this
     * batch adds no public locale.
     */
    public function test_an_arabic_panel_falls_back_to_a_content_language(): void
    {
        $journey = Journey::factory()->create([
            'slug' => 'nile-felucca',
            'title' => ['en' => 'Nile Felucca Afternoon'],
        ]);

        app()->setLocale('ar');

        $this->assertSame('Nile Felucca Afternoon', JourneyLabel::for($journey));
    }

    /** A journey with no title at all is still selectable. */
    public function test_a_journey_with_no_title_falls_back_to_its_slug(): void
    {
        $journey = Journey::factory()->create(['slug' => 'untitled-journey', 'title' => []]);

        $this->assertSame('untitled-journey', JourneyLabel::for($journey));
    }

    /** Two journeys of the same name are told apart by their address. */
    public function test_journeys_sharing_a_title_are_disambiguated_by_their_slug(): void
    {
        Journey::factory()->create(['slug' => 'luxor-spring', 'title' => ['en' => 'Luxor Day Trip'], 'status' => ContentStatus::Published]);
        Journey::factory()->create(['slug' => 'luxor-winter', 'title' => ['en' => 'Luxor Day Trip'], 'status' => ContentStatus::Published]);

        $options = JourneyLabel::options();

        $this->assertSame(
            ['Luxor Day Trip (luxor-spring)', 'Luxor Day Trip (luxor-winter)'],
            array_values($options),
        );
    }

    /** The id stays the value a select submits. */
    public function test_the_option_value_is_still_the_record_id(): void
    {
        $journey = Journey::factory()->create([
            'slug' => 'karnak-by-night',
            'title' => ['en' => 'Karnak by Night'],
            'status' => ContentStatus::Published,
        ]);

        $this->assertSame([$journey->getKey() => 'Karnak by Night'], JourneyLabel::options());
    }

    /** And the stored slug is untouched by any of it. */
    public function test_nothing_here_changes_a_stored_slug(): void
    {
        $journey = Journey::factory()->create(['slug' => 'karnak-by-night', 'title' => ['en' => 'Karnak by Night']]);

        JourneyLabel::for($journey);
        JourneyLabel::withSlug($journey);
        JourneyLabel::options(Journey::query());

        $this->assertSame('karnak-by-night', $journey->fresh()->slug);
    }

    // ── F13 and F22: lists, separators and blanks ────────────────────────

    public function test_the_list_separator_follows_the_language(): void
    {
        app()->setLocale('en');
        $this->assertSame('one, two', LocalizedText::list(['one', 'two']));

        app()->setLocale('ar');
        $this->assertSame('واحد، اثنان', LocalizedText::list(['واحد', 'اثنان']));
    }

    /** An unfinished row contributes nothing, not an empty slot. */
    public function test_a_blank_item_does_not_produce_a_dangling_separator(): void
    {
        app()->setLocale('en');

        $this->assertSame('Missing markup', LocalizedText::list(['Missing markup', '', null, '   ']));
    }

    /**
     * F22 at its source: an expense row the owner has just added has a
     * label key that EXISTS and is blank, which `??` does not fall through.
     */
    public function test_an_unnamed_expense_row_is_named_rather_than_left_empty(): void
    {
        $this->configureExchangeRate();

        // An UNSAVED journey, the way the pricing preview builds one from
        // the form's current state. The row cannot be saved — label.en is
        // required — which is precisely why the defect only ever appeared
        // on the preview, a moment after the owner pressed Add.
        $draft = new Journey;
        $draft->setAttribute('private_vehicle_cost_egp', '2000.00');
        $draft->setAttribute('passenger_markups', ['2' => '35.00']);
        $draft->setAttribute('currency', 'USD');
        $draft->setAttribute('operating_cost_items', [
            ['key' => 'item_unnamedrow01', 'label' => ['en' => ''], 'cost_egp' => null, 'basis' => 'per_traveler', 'applicability' => 'both', 'enabled' => true],
        ]);

        $missing = app(JourneyCostPricing::class)->missingInputsFor($draft, JourneyBookingType::Private, 2);

        $this->assertContains(__('journey_setup.unnamed_expense'), $missing);
        $this->assertNotContains('', $missing);
        // And never the stable key, which the owner has never seen.
        $this->assertNotContains('item_unnamedrow01', $missing);
    }

    // ── F8: expense names in the reconciliation ──────────────────────────

    /** The expense's own Arabic name, which the journey stored all along. */
    public function test_an_expense_name_is_shown_in_the_panel_language(): void
    {
        $departure = $this->departureWithTranslatedExpense();

        app()->setLocale('ar');

        $labels = array_column(app(JourneyDepartureReconciliation::class)->lines($departure), 'label');

        $this->assertContains('تصاريح الآثار', $labels);
        $this->assertNotContains('Attraction permits', $labels);
    }

    public function test_the_same_expense_reads_in_english_on_an_english_panel(): void
    {
        $departure = $this->departureWithTranslatedExpense();

        app()->setLocale('en');

        $this->assertContains(
            'Attraction permits',
            array_column(app(JourneyDepartureReconciliation::class)->lines($departure), 'label'),
        );
    }

    /**
     * The snapshot carries the translations it was taken with, so a later
     * rename cannot change what a historical line says it was for.
     */
    public function test_a_frozen_line_keeps_the_name_it_was_agreed_under(): void
    {
        $departure = $this->departureWithTranslatedExpense();

        $snapshot = app(JourneyDepartureCosting::class)->snapshotFor($departure);
        $this->assertNotNull($snapshot);

        $line = collect($snapshot['lines'])->firstWhere('key', 'item_permits0001');
        $this->assertNotNull($line);
        $this->assertSame('Attraction permits', $line['label_translations']['en']);
        $this->assertSame('تصاريح الآثار', $line['label_translations']['ar']);

        // Renaming the journey's expense now must not rewrite the snapshot.
        $journey = $departure->journey;
        $journey->operating_cost_items = [[
            'key' => 'item_permits0001',
            'label' => ['en' => 'Something else entirely', 'ar' => 'شيء آخر تماماً'],
            'cost_egp' => '2500.00',
            'basis' => 'per_traveler',
            'applicability' => 'both',
            'enabled' => true,
        ]];
        $journey->save();

        $this->assertSame('Attraction permits', $line['label_translations']['en']);
    }

    /** A snapshot taken before translations existed still reads correctly. */
    public function test_a_snapshot_with_only_a_stored_string_is_shown_as_written(): void
    {
        app()->setLocale('ar');

        $this->assertSame(
            'Attraction permits',
            LocalizedText::pick(null, LocalizedText::pick('Attraction permits', 'item_x')),
        );
    }

    // ── F12: booking type labels ─────────────────────────────────────────

    /**
     * The option used to read "Group (4–255)". 255 is the width of a
     * database column.
     */
    public function test_no_booking_type_option_claims_a_party_of_255(): void
    {
        foreach ([
            __('admin.journey_bookings.booking_type_private_option', [
                'label' => JourneyBookingType::Private->label(),
                'min' => JourneyBookingType::Private->minTravelers(),
                'max' => JourneyBookingType::Private->maxTravelers(),
            ]),
            __('admin.journey_bookings.booking_type_group_option', [
                'label' => JourneyBookingType::Group->label(),
                'min' => JourneyBookingType::Group->minTravelers(),
            ]),
        ] as $option) {
            $this->assertStringNotContainsString('255', $option);
        }
    }

    /** The three real limits are each stated, and none of them changed. */
    public function test_the_helper_states_the_automatic_and_fleet_limits(): void
    {
        $helper = __('admin.journey_bookings.booking_type_helper', [
            'auto' => JourneyCostPricing::AUTO_PRICED_MAX_PARTY,
            'fleet' => JourneyBookingType::Group->maxTravelers(),
        ]);

        $this->assertStringContainsString('12', $helper);
        $this->assertStringContainsString('16', $helper);

        $this->assertSame(12, JourneyCostPricing::AUTO_PRICED_MAX_PARTY);
        $this->assertSame(16, JourneyBookingType::Group->maxTravelers());
        $this->assertSame(255, JourneyBookingType::Group->maxRequestTravelers());
        $this->assertSame(3, JourneyBookingType::Private->maxTravelers());
    }

    // ── F20: the merge projection's profit clause ────────────────────────

    /**
     * The reason is a clause now, so it can follow a colon without putting
     * a full stop in the middle of another sentence.
     */
    public function test_the_unavailable_profit_reason_is_a_clause_not_a_sentence(): void
    {
        $message = __('admin.journey_departures.profit_projection_unavailable', [
            'reason' => __('admin.journey_departures.cost_not_estimable_reason'),
        ]);

        $this->assertStringNotContainsString('. to ', $message);
        $this->assertStringNotContainsString(__('admin.journey_departures.cost_not_estimable'), $message);
        $this->assertStringEndsWith('.', $message);
    }

    // ── F19: the helper that named a tab which does not exist ────────────

    public function test_no_helper_text_sends_an_owner_to_a_pricing_tab(): void
    {
        $helper = __('admin.journeys.field_base_adult_price_legacy_helper');

        $this->assertStringNotContainsString('Pricing tab', $helper);
        $this->assertStringContainsString(__('admin.journey_pricing.section_operating_costs'), $helper);
    }

    /** A departure whose journey names one expense in two languages. */
    private function departureWithTranslatedExpense(): JourneyDeparture
    {
        $this->configureExchangeRate();

        $journey = Journey::factory()->withOperatingCosts()->create([
            'status' => ContentStatus::Published,
            'operating_cost_items' => [[
                'key' => 'item_permits0001',
                'label' => ['en' => 'Attraction permits', 'ar' => 'تصاريح الآثار'],
                'cost_egp' => '2500.00',
                'basis' => 'per_traveler',
                'applicability' => 'both',
                'enabled' => true,
            ]],
        ]);

        $date = today()->addDays(10)->toDateString();

        $departure = JourneyDeparture::factory()->for($journey)->create([
            'departure_date' => $date,
            'agreed_transportation_fee_egp' => '4000.00',
        ]);

        JourneyBooking::factory()->for($journey)->confirmed()
            ->travellingOn($date)
            ->create(['journey_departure_id' => $departure->id]);

        return $departure->fresh();
    }
}
