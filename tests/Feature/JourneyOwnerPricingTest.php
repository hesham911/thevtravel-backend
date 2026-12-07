<?php

namespace Tests\Feature;

use App\Actions\Journeys\AssignBookingToDeparture;
use App\Actions\Journeys\CreateJourneyBooking;
use App\Actions\Journeys\CreateJourneyDeparture;
use App\Enums\Journeys\JourneyBookingType;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Filament\Resources\JourneyResource\Pages\EditJourney;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Services\Journeys\JourneyBookingPricing;
use App\Services\Journeys\JourneyCatalogue;
use App\Services\Journeys\JourneyCostPricing;
use App\Services\Journeys\JourneyDepartureCosting;
use App\Services\Journeys\JourneyExtras;
use Database\Seeders\LuxorDayTripFromHurghadaSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

class JourneyOwnerPricingTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    private function item(string $key, ?string $cost, string $basis = 'per_traveler', string $applies = 'both', bool $enabled = true): array
    {
        return ['key' => $key, 'label' => ['en' => $key], 'cost_egp' => $cost, 'basis' => $basis, 'applicability' => $applies, 'enabled' => $enabled];
    }

    private function luxor(): Journey
    {
        $journey = $this->publishedJourney();
        $journey->update([
            'operating_cost_items' => [$this->item('permits', '2500'), $this->item('lunch', '500'), $this->item('guide', '3000', 'per_departure')],
            // This journey's own key for the guide's service, because its
            // expense rows are its own. The association is a key, so a
            // journey that renames or re-keys its expenses has to say which
            // row the guide is — it is never guessed from the name.
            'guide_service_item_key' => 'guide',
            'passenger_markups' => [1 => '40', 2 => '35', 3 => '30', 4 => '25', 5 => '24', 6 => '23', 7 => '22', 8 => '20'],
        ]);

        return $journey;
    }

    public static function referencePrices(): array
    {
        return [[1, '336.00', '336.00'], [2, '203.00', '406.00'], [3, '156.00', '468.00'], [4, '150.00', '600.00'], [5, '134.00', '670.00'], [6, '123.00', '738.00'], [7, '116.00', '812.00'], [8, '108.00', '864.00']];
    }

    #[DataProvider('referencePrices')]
    public function test_owner_reference_prices_and_reconciled_totals(int $count, string $unit, string $total): void
    {
        $journey = $this->luxor();
        $price = app(JourneyCostPricing::class)->price($journey, JourneyBookingType::defaultFor($count), $count);
        $this->assertSame($unit, $price->adultPriceUsd);
        $this->assertSame($total, $price->allAdultRevenueUsd());
        $this->assertSame($total, app(JourneyBookingPricing::class)->quote($journey, now()->addDays(10), $count)->total);
        $this->assertSame('unit-ceiling-whole-usd-then-quantity', $price->toSnapshot()['rounding_policy']);
    }

    public function test_public_booking_406_snapshot_stale_quote_and_owner_changes(): void
    {
        $journey = $this->luxor();
        $party = ['travel_date' => now()->addDays(10)->toDateString(), 'adults_count' => 2, 'booking_type' => 'private'];
        $quoteUrl = '/api/public/journeys/'.$journey->slug.'/price-quote';
        $quote = $this->postJson($quoteUrl, $party)->assertOk()->assertJsonPath('data.total', '406.00')->json('data');
        $payload = [...$party, 'journey_id' => $journey->id, 'full_name' => 'TEST ONLY Owner Pricing', 'phone_country_code' => '+1', 'phone_number' => '2025550123', 'quote_token' => $quote['quote_token']];
        $this->postJson('/api/public/journey-bookings', [...$payload, 'original_price_amount' => '1.00'])->assertSuccessful();
        $booking = $journey->bookings()->firstOrFail();
        $this->assertSame('406.00', $booking->original_price_amount);
        $snapshot = $booking->original_price_breakdown;
        $markups = $journey->passenger_markups;
        $markups[2] = '10';
        $journey->update(['passenger_markups' => $markups]);
        $this->postJson('/api/public/journey-bookings', $payload)->assertStatus(409);
        $new = $this->postJson($quoteUrl, $party)->assertOk()->assertJsonPath('data.total', '330.00')->json('data');
        $this->postJson('/api/public/journey-bookings', [...$payload, 'quote_token' => $new['quote_token']])->assertSuccessful();
        $this->assertSame('330.00', $journey->bookings()->latest('id')->firstOrFail()->original_price_amount);
        $items = $journey->operating_cost_items;
        $items[0]['cost_egp'] = '3000';
        $journey->update(['operating_cost_items' => $items]);
        $this->postJson('/api/public/journey-bookings', [...$payload, 'quote_token' => $new['quote_token']])->assertStatus(409);
        $this->postJson($quoteUrl, $party)->assertOk()->assertJsonPath('data.total', '352.00');
        $this->assertSame($snapshot, $booking->fresh()->original_price_breakdown);
        $this->assertSame('406.00', $booking->fresh()->original_price_amount);
    }

    public function test_preview_has_twelve_rows_and_missing_markups_never_fall_back(): void
    {
        $journey = $this->luxor();
        $journey->update(['minibus_cost_egp' => '14000']);
        $pricing = app(JourneyCostPricing::class);
        $rows = $pricing->previewTable($journey);
        $this->assertCount(12, $rows);
        $this->assertSame(range(1, 12), array_column($rows, 'traveler_count'));
        $this->assertNull($rows[8]['price']);
        $this->assertContains('passenger_markups.9', $rows[8]['missing']);
        $this->assertFalse($pricing->canPrice($journey, JourneyBookingType::Group, 9));
        $other = $this->luxor();
        $other->update(['passenger_markups' => [2 => '10']]);
        $this->assertSame('165.00', $pricing->price($other, JourneyBookingType::Private, 2)->adultPriceUsd);
        $this->assertSame('203.00', $pricing->price($journey, JourneyBookingType::Private, 2)->adultPriceUsd);
    }

    public function test_cost_editor_live_unsaved_changes_save_and_reload(): void
    {
        $this->seedPermissions();
        $journey = $this->luxor();
        $admin = $this->adminWith('content.view', 'content.update', 'journey_pricing.view', 'journey_pricing.update');
        $form = Livewire::actingAs($admin, 'admin')->test(EditJourney::class, ['record' => $journey->id])
            ->assertSuccessful()->assertSee('$203.00');
        $form->fillForm(['passenger_markups.2' => '10'])->assertSee('$165.00');
        // Stored as entered and untouched by the unsaved edit: percentages
        // are normalised to two decimals when they are saved.
        $this->assertSame('35.00', $journey->fresh()->passenger_markups[2]);
        $items = $journey->operating_cost_items;
        $items[0]['cost_egp'] = '3000';
        $form->fillForm(['expense_editor' => app(JourneyExtras::class)->editorRows(['operating_cost_items' => $items])])->assertSee('$176.00');
        $form->call('save')->assertHasNoFormErrors();
        $this->assertSame('10.00', $journey->fresh()->passenger_markups[2]);
        Livewire::test(EditJourney::class, ['record' => $journey->id])->assertSee('$176.00');
        $this->assertSame('352.00', app(JourneyBookingPricing::class)->quote($journey->fresh(), now()->addDays(10), 2)->total);
    }

    public function test_each_count_is_priced_for_the_vehicle_it_must_travel_in(): void
    {
        $journey = $this->luxor();
        $journey->update(['minibus_cost_egp' => '14000']);
        $pricing = app(JourneyCostPricing::class);

        $this->assertSame(
            [...array_fill(0, 3, 'private_car'), ...array_fill(0, 5, 'microbus'), ...array_fill(0, 4, 'minibus')],
            array_map(fn (array $row): string => $row['vehicle']->value, $pricing->previewTable($journey)),
        );

        // Take the microbus back out and exactly the counts that need one
        // stop being sellable. Nothing falls back to another vehicle's cost.
        $journey->update(['microbus_cost_egp' => null]);
        $rows = $pricing->previewTable($journey);
        $priced = array_values(array_filter(array_map(
            fn (array $row): ?int => $row['price'] === null ? null : $row['traveler_count'],
            $rows,
        ), fn (?int $count): bool => $count !== null));

        $this->assertSame([1, 2, 3], $priced);
        foreach ([4, 5, 6, 7, 8] as $count) {
            $this->assertContains('microbus_cost_egp', $rows[$count - 1]['missing']);
        }
    }

    public function test_the_public_payloads_never_carry_the_operations_egp_costs(): void
    {
        $journey = $this->luxor();
        $party = ['booking_type' => 'group', 'travel_date' => now()->addDays(10)->toDateString(), 'adults_count' => 8];

        $quote = $this->postJson('/api/public/journeys/'.$journey->slug.'/price-quote', $party)->assertOk()->json('data');
        $detail = $this->getJson('/api/public/journeys/'.$journey->slug)->assertOk()->json('data');

        foreach ([$quote, $detail] as $payload) {
            $encoded = json_encode($payload);
            $this->assertStringNotContainsString('egp', strtolower($encoded));
            $this->assertStringNotContainsString('cost', strtolower($encoded));
            // The whole-journey operating cost, were it leaked at any depth.
            $this->assertStringNotContainsString('36000', $encoded);
        }

        // The owner's own 20% for a party of eight, and nothing else.
        $this->assertSame('108.00', $quote['base_adult_price']);
    }

    public function test_every_preview_row_carries_its_own_markup_input_and_no_code_is_asked_for(): void
    {
        $this->seedPermissions();
        $journey = $this->luxor();
        $admin = $this->adminWith('content.view', 'content.update', 'journey_pricing.view', 'journey_pricing.update');

        $form = Livewire::actingAs($admin, 'admin')->test(EditJourney::class, ['record' => $journey->id])->assertSuccessful();

        // One editable percentage per traveller count, in the row it prices,
        // carrying the percentage already saved for it.
        foreach (range(1, 12) as $count) {
            $form->assertSee('data.passenger_markups.'.$count, escape: false);
        }
        // Row 2 shows the percentage it is already configured with, in its
        // own input, rather than an empty box beside a calculated price.
        $this->assertMatchesRegularExpression('/value="35"[^>]*data\.passenger_markups\.2"/', $form->html());

        // The identity each cost carries is never put to the owner.
        $form->assertDontSee(__('journey_setup.code'));
    }

    public function test_a_cost_added_without_a_code_keeps_its_identity_when_renamed(): void
    {
        $this->seedPermissions();
        $journey = $this->luxor();
        $admin = $this->adminWith('content.view', 'content.update', 'journey_pricing.view', 'journey_pricing.update');

        Livewire::actingAs($admin, 'admin')->test(EditJourney::class, ['record' => $journey->id])
            ->fillForm(['expense_editor' => [
                ...app(JourneyExtras::class)->editorRows(['operating_cost_items' => $journey->operating_cost_items]),
                ['label' => ['en' => 'Boat crossing'], 'cost_egp' => '250.00', 'basis' => 'per_traveler', 'kind' => 'mandatory', 'applicability' => 'both', 'enabled' => true],
            ]])
            ->call('save')
            ->assertHasNoFormErrors();

        $added = $journey->fresh()->operating_cost_items[3];
        $this->assertMatchesRegularExpression('/^item_[a-z0-9]{12}$/', $added['key']);
        $this->assertSame('250.00', $added['cost_egp']);

        // Renaming the customer-facing name leaves the identity alone, so
        // nothing that refers to this cost is detached from it.
        $renamed = $journey->fresh()->operating_cost_items;
        $renamed[3]['label']['en'] = 'River crossing';

        Livewire::actingAs($admin, 'admin')->test(EditJourney::class, ['record' => $journey->id])
            ->fillForm(['expense_editor' => app(JourneyExtras::class)->editorRows(['operating_cost_items' => $renamed])])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($added['key'], $journey->fresh()->operating_cost_items[3]['key']);
        $this->assertSame('River crossing', $journey->fresh()->operating_cost_items[3]['label']['en']);
        // The other rows, and their stored translations, are untouched.
        $this->assertEquals($journey->operating_cost_items[0], $journey->fresh()->operating_cost_items[0]);
    }

    public function test_saving_the_pricing_form_leaves_every_stored_translation_alone(): void
    {
        $this->seedPermissions();
        $journey = $this->luxor();
        $items = $journey->operating_cost_items;
        $items[0]['label'] = ['en' => 'Attraction permits', 'ar' => 'تصاريح المزارات', 'fr' => 'Permis des sites'];
        $journey->update(['operating_cost_items' => $items]);

        $admin = $this->adminWith('content.view', 'content.update', 'journey_pricing.view', 'journey_pricing.update');

        // A save that touches something else entirely: the owner changes a
        // markup and the names stay exactly as they were, in every language.
        Livewire::actingAs($admin, 'admin')->test(EditJourney::class, ['record' => $journey->id])
            ->fillForm(['passenger_markups.2' => '30'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertEqualsCanonicalizing(
            ['en' => 'Attraction permits', 'ar' => 'تصاريح المزارات', 'fr' => 'Permis des sites'],
            $journey->fresh()->operating_cost_items[0]['label'],
        );
        $this->assertSame('30.00', $journey->fresh()->passenger_markups[2]);
    }

    public function test_a_row_that_cannot_be_priced_says_what_it_needs_in_the_owners_words(): void
    {
        $this->seedPermissions();
        $journey = $this->luxor();
        $admin = $this->adminWith('content.view', 'content.update', 'journey_pricing.view', 'journey_pricing.update');

        Livewire::actingAs($admin, 'admin')->test(EditJourney::class, ['record' => $journey->id])
            ->assertSuccessful()
            // 9 to 12 have neither a priced minibus nor a markup of their own.
            ->assertSee(__('admin.journey_pricing.field_minibus_cost_egp'))
            ->assertSee(__('journey_setup.missing_markup'));
    }

    public function test_content_editor_cannot_forge_markups_or_cost_items(): void
    {
        $this->seedPermissions();
        $journey = $this->luxor();
        $before = $journey->fresh()->only(['operating_cost_items', 'passenger_markups']);
        Livewire::actingAs($this->adminWith('content.view', 'content.update'), 'admin')->test(EditJourney::class, ['record' => $journey->id])
            ->set('data.passenger_markups.2', '0')->set('data.operating_cost_items', [])->call('save')->assertHasNoFormErrors();
        $this->assertSame($before, $journey->fresh()->only(array_keys($before)));
    }

    public function test_public_minimum_context_and_sort_follow_all_counts(): void
    {
        $journey = $this->luxor();
        $this->getJson('/api/public/journeys/'.$journey->slug)->assertOk()
            ->assertJsonPath('data.price.amount', '108.00')->assertJsonPath('data.price.context.travelers', 8)
            ->assertJsonPath('data.price.context.booking_type', 'group');
        $other = $this->luxor();
        $other->update(['passenger_markups' => [2 => '0']]);
        $this->assertSame([$journey->id, $other->id], app(JourneyCatalogue::class)->paginate(sort: 'price-asc')->pluck('id')->all());
        $journey->update(['passenger_markups' => [1 => '0', 8 => '999']]);
        $this->getJson('/api/public/journeys/'.$journey->slug)->assertOk()->assertJsonPath('data.price.context.travelers', 1)->assertJsonPath('data.price.amount', '240.00');
        $this->assertSame([$other->id, $journey->id], app(JourneyCatalogue::class)->paginate(sort: 'price-asc')->pluck('id')->all());
        $journey->update(['passenger_markups' => []]);
        $this->getJson('/api/public/journeys/'.$journey->slug)->assertOk()->assertJsonPath('data.price.amount', null)->assertJsonPath('data.price.context', null);
    }

    public function test_children_and_infants_count_for_costs_markups_and_capacity(): void
    {
        $journey = $this->luxor();
        $quote = app(JourneyBookingPricing::class)->quote($journey, now()->addDays(10), 1, [], childrenCount: 1, youngChildrenCount: 1);
        $this->assertSame(3, $quote->travelerCount);
        $this->assertSame('156.00', $quote->baseAdultPrice);
        $this->assertSame('234.00', $quote->total);
        $this->assertSame('18000.00', $quote->operating->totalCostEgp);
        $this->assertSame('-126.00', $quote->profit());
        $quote = app(JourneyBookingPricing::class)->quote($journey, now()->addDays(10), 2, [], childrenCount: 1, youngChildrenCount: 1);
        $this->assertSame(JourneyBookingType::Group, $quote->bookingType);
        $this->assertSame('375.00', $quote->total);
        $this->expectException(JourneyBookingException::class);
        app(JourneyBookingPricing::class)->quote($journey, now()->addDays(10), 0, [], childrenCount: 2);
    }

    public function test_cost_crud_applicability_bases_disabled_and_optional_charges(): void
    {
        $journey = $this->luxor();
        $items = [...$journey->operating_cost_items, $this->item('private_fee', '100', 'per_booking', 'private'), $this->item('group_fee', '500', 'per_departure', 'group'), $this->item('disabled', '9999', enabled: false)];
        $journey->update(['operating_cost_items' => $items, 'booking_options' => [[...$this->item('boat', '100', 'per_booking'), 'selling_price_usd' => '7.50']]]);
        $pricing = app(JourneyBookingPricing::class);
        $plain = $pricing->quote($journey, now()->addDays(10), 2);
        $this->assertSame('15100.00', $plain->operating->totalCostEgp);
        $selected = $pricing->quote($journey, now()->addDays(10), 2, selectedOptions: 'boat');
        $this->assertSame('15200.00', $selected->operating->totalCostEgp);
        $this->assertSame('408.00', $plain->total);
        $this->assertSame('415.50', $selected->total);
        $this->assertSame('7.50', collect($selected->toPublicArray()['lines'])->firstWhere('band', 'extra')['amount']);
        $journey->update(['operating_cost_items' => array_slice($items, 0, 3)]);
        $this->assertSame('406.00', $pricing->quote($journey, now()->addDays(10), 2)->total);
        $this->assertSame('108.00', app(JourneyCostPricing::class)->lowestAdultPrice($journey));
    }

    public function test_missing_dynamic_cost_or_vehicle_and_missing_optional_sale_block_quotes(): void
    {
        $journey = $this->luxor();
        $items = $journey->operating_cost_items;
        $items[0]['cost_egp'] = null;
        $journey->update(['operating_cost_items' => $items]);
        $this->assertNull(app(JourneyCostPricing::class)->lowestAdultPrice($journey));
        $journey = $this->luxor();
        $journey->update(['passenger_markups' => [9 => '10']]);
        $this->assertNull(app(JourneyCostPricing::class)->lowestAdultPrice($journey));
        $journey->update(['passenger_markups' => [2 => '35'], 'booking_options' => [$this->item('unpriced_sale', '50', 'per_booking')]]);
        $this->expectException(JourneyBookingException::class);
        app(JourneyBookingPricing::class)->quote($journey, now()->addDays(10), 2, selectedOptions: 'unpriced_sale');
    }

    public function test_duplicate_cost_codes_across_mandatory_and_optional_lists_are_rejected(): void
    {
        $journey = $this->luxor();
        $this->expectException(ValidationException::class);
        $journey->update(['booking_options' => [$this->item('permits', '50')]]);
    }

    public function test_shared_group_departure_expenses_are_accounted_once(): void
    {
        $this->seedPermissions();
        $journey = $this->luxor();
        $journey->update(['operating_cost_items' => [...$journey->operating_cost_items, $this->item('booking_fee', '500', 'per_booking')]]);
        $admin = $this->journeyAdmin();
        $departure = app(CreateJourneyDeparture::class)->handle($admin, $journey, now()->addDays(10)->toDateString());
        foreach ([1, 2] as $number) {
            $booking = app(CreateJourneyBooking::class)->handle(['journey_id' => $journey->id, 'full_name' => 'TEST ONLY '.$number, 'phone_country_code' => '+1', 'phone_number' => '2025550123', 'travel_date' => now()->addDays(10)->toDateString(), 'adults_count' => 4, 'booking_type' => 'group'], $admin);
            app(AssignBookingToDeparture::class)->handle($admin, $departure, $booking);
        }
        $this->assertSame('37000.00', app(JourneyDepartureCosting::class)->for($departure->fresh())->estimatedCostEgp);
    }

    public function test_reseeding_preserves_owner_configuration_of_the_reference_luxor_draft(): void
    {
        $this->seed(LuxorDayTripFromHurghadaSeeder::class);
        $journey = Journey::where('slug', 'luxor-day-trip-from-hurghada')->firstOrFail();
        $this->assertSame('35.00', $journey->passenger_markups[2]);
        $this->assertSame('6000.00', $journey->private_vehicle_cost_egp);
        $journey->update(['passenger_markups' => [2 => '17'], 'operating_cost_items' => [$this->item('owner_cost', '99')]]);
        $before = $journey->fresh()->only(['passenger_markups', 'operating_cost_items']);
        $this->seed(LuxorDayTripFromHurghadaSeeder::class);
        $this->assertSame($before, $journey->fresh()->only(array_keys($before)));
    }

    public function test_console_configuration_never_supplies_default_costs_or_markups(): void
    {
        $journey = Journey::factory()->draft()->create();
        $this->artisan('journeys:configure-pricing', ['slug' => $journey->slug])->assertSuccessful();
        $this->assertNull($journey->fresh()->passenger_markups);
        $this->assertNull($journey->fresh()->private_vehicle_cost_egp);
        $this->artisan('journeys:configure-pricing', ['slug' => $journey->slug, '--markup' => ['2=10']])->assertSuccessful();
        $this->assertSame([2 => '10.00'], $journey->fresh()->passenger_markups);
        $this->assertNull($journey->fresh()->microbus_cost_egp);
        // The command configures vehicles and markups only: expenses are
        // rows with stable keys and are never guessed at from an option.
        $this->assertNull($journey->fresh()->operating_cost_items);
    }

    public function test_optional_per_traveler_charges_preserve_child_discounts_and_free_infants(): void
    {
        $journey = $this->luxor();
        $journey->update(['booking_options' => [[...$this->item('boat', '100'), 'selling_price_usd' => '10']]]);
        $quote = app(JourneyBookingPricing::class)->quote($journey, now()->addDays(10), 2, [], selectedOptions: 'boat', childrenCount: 1, youngChildrenCount: 1);
        $this->assertSame('24400.00', $quote->operating->totalCostEgp);
        $this->assertSame('400.00', $quote->total);
        $this->assertSame('640.00', $quote->operating->allAdultRevenueUsd());
        $this->assertSame('240.00', $quote->ageDiscountTotal());
        $extras = collect($quote->toPublicArray()['lines'])->where('band', 'extra')->keyBy('age_band');
        $this->assertSame('20.00', $extras['adult']['amount']);
        $this->assertSame('5.00', $extras['child']['amount']);
        $this->assertSame('0.00', $extras['infant']['amount']);
    }

    /**
     * The journey used by the optional-extra tests: a boat trip charged for
     * each traveller and a picnic charged once for the booking, on top of
     * the mandatory costs the markup is calculated from.
     */
    private function withExtras(): Journey
    {
        $journey = $this->luxor();
        $journey->update(['booking_options' => [
            [...$this->item('boat', '100'), 'label' => ['en' => 'Boat trip', 'ar' => 'رحلة بالقارب'], 'selling_price_usd' => '10.00'],
            [...$this->item('picnic', '200', 'per_booking'), 'label' => ['en' => 'Picnic', 'ar' => 'نزهة'], 'selling_price_usd' => '15.00'],
        ]]);

        return $journey;
    }

    public function test_the_expense_form_asks_nothing_technical_and_keeps_what_it_does_not_show(): void
    {
        $this->seedPermissions();
        $journey = $this->luxor();
        // A row restricted to Group bookings, set up before the selector was
        // taken off the form. The owner is no longer asked about it.
        $journey->update([
            'operating_cost_items' => [
                ...$journey->operating_cost_items,
                $this->item('group_fee', '500', 'per_departure', 'group'),
            ],
            'booking_options' => [[...$this->item('boat', '100'), 'selling_price_usd' => '10.00']],
        ]);
        $admin = $this->adminWith('content.view', 'content.update', 'journey_pricing.view', 'journey_pricing.update');

        $form = Livewire::actingAs($admin, 'admin')
            ->test(EditJourney::class, ['record' => $journey->id])
            ->assertSuccessful()
            // The row button behind which the private/group selector used to
            // live is now only about languages, and says so on its face.
            // It was an icon with no visible text until F19; the words it
            // used to carry only as an accessible label are now the label,
            // and "Name in other languages" is the dialog it opens.
            ->assertSee(__('journey_setup.row_languages'))
            // The requirement that governs the customer's extras has a
            // section and a name of its own, away from the expense table.
            ->assertSee(__('journey_setup.customer_extras'));

        // The selection requirement is no longer part of the expense table,
        // and is still editable and still saved.
        $form->fillForm(['option_required' => true])->call('save')->assertHasNoFormErrors();

        $fresh = $journey->fresh();
        $this->assertTrue($fresh->option_required);
        // Saving the form did not quietly widen the restricted row to both
        // kinds of booking, although nothing on the screen mentions it.
        $this->assertSame('group', collect($fresh->operating_cost_items)->firstWhere('key', 'group_fee')['applicability']);
        $this->assertSame('500.00', collect($fresh->operating_cost_items)->firstWhere('key', 'group_fee')['cost_egp']);
        // A Group-only expense is not charged to a Private party, and the
        // chosen extra is: 15 000 of mandatory cost plus 100 EGP a head.
        $this->assertSame('15200.00', app(JourneyCostPricing::class)->price($fresh, JourneyBookingType::Private, 2, ['boat'], indicative: false)->totalCostEgp);
    }

    public function test_any_number_of_optional_extras_can_be_added_and_dropped(): void
    {
        $journey = $this->withExtras();
        $pricing = app(JourneyBookingPricing::class);
        $date = now()->addDays(10);

        // Nothing chosen: neither extra contributes a cost or a charge, and
        // the quote is the plain two-traveller price.
        $none = $pricing->quote($journey, $date, 2);
        $this->assertSame([], $none->selectedOptionKeys());
        $this->assertSame('15000.00', $none->operating->totalCostEgp);
        $this->assertSame('406.00', $none->total);

        // Both: 100 EGP a head and 200 EGP once on the cost side, $10 a head
        // and $15 once on the selling side. The adult fare is unchanged,
        // because the journey's markup is never applied to an extra.
        $both = $pricing->quote($journey, $date, 2, selectedOptions: ['boat', 'picnic']);
        $this->assertSame(['boat', 'picnic'], $both->selectedOptionKeys());
        $this->assertSame('15400.00', $both->operating->totalCostEgp);
        $this->assertSame('203.00', $both->baseAdultPrice);
        $this->assertSame('441.00', $both->total);

        // One deselected: only the other one's cost and charge remain.
        $one = $pricing->quote($journey, $date, 2, selectedOptions: ['picnic']);
        $this->assertSame('15200.00', $one->operating->totalCostEgp);
        $this->assertSame('421.00', $one->total);

        // The order they were ticked in is not part of the sale.
        $this->assertSame(
            $both->toSnapshot(),
            $pricing->quote($journey, $date, 2, selectedOptions: ['picnic', 'boat'])->toSnapshot(),
        );
    }

    public function test_per_traveler_extras_follow_the_party_and_per_booking_extras_are_charged_once(): void
    {
        $journey = $this->withExtras();
        $quote = app(JourneyBookingPricing::class)->quote($journey, now()->addDays(10), 3, [], JourneyBookingType::Group, ['boat', 'picnic'], childrenCount: 1, youngChildrenCount: 1);

        $this->assertSame(5, $quote->travelerCount);
        // Five travellers eat five lunches and five boat seats are bought,
        // whatever any of them is charged.
        $this->assertSame('500.00', collect($quote->operating->extraLines)->firstWhere('key', 'boat')['total_egp']);
        $this->assertSame('200.00', collect($quote->operating->extraLines)->firstWhere('key', 'picnic')['total_egp']);

        $extras = collect($quote->toPublicArray()['lines'])->where('band', 'extra')->keyBy(fn (array $line): string => $line['key'].':'.$line['age_band']);
        // The approved child policy, which the extras already followed
        // before they could be combined: full for adults, half for 5–12,
        // nothing under five.
        $this->assertSame('30.00', $extras['boat:adult']['amount']);
        $this->assertSame('5.00', $extras['boat:child']['amount']);
        $this->assertSame('0.00', $extras['boat:infant']['amount']);
        // Once for the booking, not once per band.
        $this->assertSame('15.00', $extras['picnic:booking']['amount']);
        $this->assertCount(1, collect($quote->toPublicArray()['lines'])->where('key', 'picnic'));
    }

    public function test_requiring_an_extra_with_none_offerable_is_reported_in_the_owners_words(): void
    {
        $journey = $this->luxor();
        // The requirement is on, but the one extra has no customer charge,
        // so there is nothing the customer could choose.
        $journey->update([
            'option_required' => true,
            'booking_options' => [$this->item('boat', '100', 'per_booking')],
        ]);

        $missing = app(JourneyCostPricing::class)->missingInputsFor($journey, JourneyBookingType::Private, 2);
        $this->assertContains('selected_options', $missing);
        $this->assertNull(app(JourneyCostPricing::class)->previewTable($journey)[1]['price']);

        app()->setLocale('ar');
        $this->assertStringNotContainsString('selected_options', __('admin.journey_pricing.field_selected_options'));

        // Give it a charge and the row prices again.
        $journey->update(['booking_options' => [[...$this->item('boat', '100', 'per_booking'), 'selling_price_usd' => '10.00']]]);
        $this->assertNotContains('selected_options', app(JourneyCostPricing::class)->missingInputsFor($journey->fresh(), JourneyBookingType::Private, 2));
    }

    public function test_an_extra_the_journey_does_not_offer_is_refused_rather_than_ignored(): void
    {
        $journey = $this->withExtras();
        $this->expectException(JourneyBookingException::class);
        app(JourneyBookingPricing::class)->quote($journey, now()->addDays(10), 2, selectedOptions: ['boat', 'forged']);
    }

    public function test_extras_stay_optional_and_the_public_payload_shows_the_charge_but_never_the_cost(): void
    {
        $journey = $this->withExtras();
        $journey->update(['booking_options' => [
            ...$journey->booking_options,
            [...$this->item('closed', '300', enabled: false), 'selling_price_usd' => '20.00'],
        ]]);

        // Nothing requires a selection, so a booking with no extra is a
        // normal booking.
        $this->assertFalse((bool) $journey->option_required);
        $this->assertSame('406.00', app(JourneyBookingPricing::class)->quote($journey, now()->addDays(10), 2)->total);

        $offered = app(JourneyExtras::class)->publicOptions($journey);
        $this->assertSame(['boat', 'picnic'], array_column($offered, 'key'));
        $this->assertSame([
            'key' => 'boat',
            'label' => 'Boat trip',
            'available' => true,
            'price' => '10.00',
            'currency' => 'USD',
            'basis' => 'per_traveler',
        ], $offered[0]);
        $this->assertSame('per_booking', $offered[1]['basis']);
        foreach ($offered as $option) {
            $this->assertArrayNotHasKey('cost_egp', $option);
        }

        app()->setLocale('ar');
        $this->assertSame('رحلة بالقارب', app(JourneyExtras::class)->publicOptions($journey)[0]['label']);
    }

    public function test_the_public_booking_is_bound_to_the_exact_set_of_extras_that_was_quoted(): void
    {
        $this->seedPermissions();
        $journey = $this->withExtras();
        $party = ['travel_date' => now()->addDays(10)->toDateString(), 'adults_count' => 2, 'booking_type' => 'private', 'selected_options' => ['boat']];

        $detail = $this->getJson('/api/public/journeys/'.$journey->slug)->assertOk()->json('data.booking_options');
        $this->assertSame([['boat', '10.00', 'per_traveler'], ['picnic', '15.00', 'per_booking']], array_map(
            fn (array $option): array => [$option['key'], $option['price'], $option['basis']],
            $detail,
        ));

        $quote = $this->postJson('/api/public/journeys/'.$journey->slug.'/price-quote', $party)->assertOk()->json('data');
        $this->assertSame(['boat'], $quote['selected_options']);
        $this->assertSame('426.00', $quote['total']);

        $payload = [...$party, 'journey_id' => $journey->id, 'full_name' => 'TEST ONLY Extras', 'phone_country_code' => '+1', 'phone_number' => '2025550123', 'quote_token' => $quote['quote_token']];

        // Adding one after the quote was signed is refused, not charged.
        $this->postJson('/api/public/journey-bookings', [...$payload, 'selected_options' => ['boat', 'picnic']])->assertStatus(409);
        $this->assertDatabaseCount('journey_bookings', 0);

        $this->postJson('/api/public/journey-bookings', $payload)->assertCreated();
        $booking = JourneyBooking::query()->sole();
        $snapshot = $booking->original_price_breakdown;
        $this->assertSame(['boat'], $snapshot['selected_options']);
        $this->assertSame('426.00', $snapshot['total']);

        // The owner raising the charge leaves the sold booking alone.
        $journey->update(['booking_options' => [
            [...$journey->booking_options[0], 'selling_price_usd' => '99.00'],
            $journey->booking_options[1],
        ]]);
        $this->assertSame($snapshot, $booking->fresh()->original_price_breakdown);
        $this->assertSame('604.00', app(JourneyBookingPricing::class)->quote($journey->fresh(), now()->addDays(10), 2, selectedOptions: ['boat'])->total);
    }

    public function test_signed_discounted_quote_preserves_fractional_extra_charges_in_the_saved_snapshot(): void
    {
        $journey = $this->withExtras();
        $journey->update(['booking_options' => [
            [...$journey->booking_options[0], 'selling_price_usd' => '7.55'],
            [...$journey->booking_options[1], 'selling_price_usd' => '15.25'],
        ]]);
        $party = [
            'travel_date' => now()->addDays(10)->toDateString(), 'booking_type' => 'private',
            'adults_count' => 1, 'children_count' => 1, 'selected_options' => ['boat', 'picnic'],
        ];

        $quote = $this->postJson('/api/public/journeys/'.$journey->slug.'/price-quote', $party)
            ->assertOk()->assertJsonPath('data.base_adult_price', '203.00')
            ->assertJsonPath('data.total', '331.08')->json('data');
        $extras = collect($quote['lines'])->where('band', 'extra')->keyBy(fn (array $line): string => $line['key'].':'.$line['age_band']);
        $this->assertSame('7.55', $extras['boat:adult']['amount']);
        $this->assertSame('3.78', $extras['boat:child']['amount']);
        $this->assertSame('15.25', $extras['picnic:booking']['amount']);

        $this->postJson('/api/public/journey-bookings', [
            ...$party, 'journey_id' => $journey->id, 'full_name' => 'Fractional Extras Guest',
            'phone_country_code' => '+1', 'phone_number' => '2025550123', 'quote_token' => $quote['quote_token'],
        ])->assertCreated()->assertJsonPath('data.price.calculated_total', '331.08');

        $booking = JourneyBooking::query()->sole();
        $this->assertSame('331.08', $booking->original_price_amount);
        $this->assertSame('331.08', $booking->original_price_breakdown['total']);
        $this->assertSame('unit-ceiling-whole-usd-then-quantity', $booking->original_price_breakdown['cost_model']['rounding_policy']);
        $this->assertJsonStringEqualsJsonString(json_encode($quote['lines']), json_encode($booking->original_price_breakdown['lines']));
    }

    public function test_mandatory_activity_uses_the_owner_cost_builder_in_quotes_and_catalogue_sorting(): void
    {
        $journey = $this->luxor();
        $journey->update([
            'slug' => 'luxor-balloon-tour-from-hurghada',
            'operating_cost_items' => [...$journey->operating_cost_items, $this->item('balloon', '1000')],
            'activity_policy' => ['eligibility' => 'Owner fixture', 'weather' => 'Owner fixture', 'cancellation' => 'Owner fixture', 'behavior' => 'mandatory', 'approved' => true],
        ]);
        $other = $this->luxor();
        $this->assertSame('132.00', app(JourneyCostPricing::class)->lowestAdultPrice($journey));
        $this->assertSame([$journey->id, $other->id], app(JourneyCatalogue::class)->paginate(sort: 'price-desc')->pluck('id')->all());
    }

    // ── The expense table's six editable controls ────────────────────────

    /**
     * A table repeater maps its schema onto its columns BY POSITION, and
     * stops rendering a row the moment it has filled the last column. A
     * field that is only ->hidden() still takes a column — Filament skips
     * nothing but a `Hidden` component — so the invisible fields that a row
     * carries (its key, its other languages, its applicability) used to eat
     * five of the six columns and push every control after the name off the
     * row entirely. The name was the only thing an owner could edit, and it
     * sat under the "supplier cost" header.
     *
     * The guard is the one that would have caught it: every editable control
     * is addressable, in its own cell, in the order the headers promise.
     */
    public function test_every_editable_control_in_an_expense_row_is_rendered(): void
    {
        $this->seedPermissions();
        $journey = $this->luxor();
        $journey->update(['booking_options' => [[...$this->item('boat', '100'), 'selling_price_usd' => '10.00']]]);
        $admin = $this->adminWith('content.view', 'content.update', 'journey_pricing.view', 'journey_pricing.update');

        $html = Livewire::actingAs($admin, 'admin')
            ->test(EditJourney::class, ['record' => $journey->id])
            ->assertSuccessful()
            ->html();

        $row = '#<tr[^>]*expense_editor\.([-a-f0-9]+)\.item#';
        $this->assertSame(4, preg_match_all($row, $html, $rows), 'Three mandatory expenses and one customer extra.');

        foreach ($rows[1] as $uuid) {
            foreach (['label.en', 'cost_egp', 'basis', 'kind', 'enabled'] as $field) {
                $this->assertStringContainsString("data.expense_editor.$uuid.$field", $html);
            }
        }

        // Each control in its own cell, in the header's order, rather than
        // several in one or the rest off the end of the row.
        preg_match('#<tbody.*?</tbody>#s', substr($html, strpos($html, 'fi-fo-table-repeater')), $tbody);
        preg_match_all('#<td\b.*?(?=<td\b|</tr>)#s', explode('<tr', $tbody[0])[1], $cells);
        $this->assertCount(8, $cells[0], 'A drag handle, six columns, and the row actions.');
        foreach (['label.en', 'cost_egp', 'basis', 'kind'] as $index => $field) {
            $this->assertStringContainsString($field, $cells[0][$index + 1]);
        }
        $this->assertStringContainsString('fi-fo-toggle', $cells[0][6]);

        // Nothing technical reaches the page: the stable key and the
        // booking-kind restriction are state the row carries server-side,
        // not inputs an owner can see or a payload can rewrite.
        $this->assertStringNotContainsString('expense_editor.'.$rows[1][0].'.key', $html);
        $this->assertStringNotContainsString('expense_editor.'.$rows[1][0].'.applicability', $html);
    }

    public function test_the_customer_charge_cell_is_only_filled_for_an_optional_extra(): void
    {
        $this->seedPermissions();
        $journey = $this->luxor();
        $journey->update(['booking_options' => [[...$this->item('boat', '100'), 'selling_price_usd' => '10.00']]]);
        $admin = $this->adminWith('content.view', 'content.update', 'journey_pricing.view', 'journey_pricing.update');

        $form = Livewire::actingAs($admin, 'admin')->test(EditJourney::class, ['record' => $journey->id]);
        $html = $form->html();

        preg_match_all('#<tr[^>]*expense_editor\.([-a-f0-9]+)\.item#', $html, $rows);
        [$permits, , , $boat] = $rows[1];

        // The extra has a charge to set; the mandatory expense has none, and
        // is not offered a greyed-out box to wonder about.
        $this->assertStringContainsString("data.expense_editor.$boat.selling_price_usd", $html);
        $this->assertStringNotContainsString("data.expense_editor.$permits.selling_price_usd", $html);

        // Switching the mandatory row to an extra reveals its charge in the
        // same request that changed the kind.
        $form->set("data.expense_editor.$permits.kind", JourneyExtras::OPTIONAL);
        $this->assertStringContainsString("data.expense_editor.$permits.selling_price_usd", $form->html());
    }

    /**
     * The owner's whole journey through one row, driven the way the screen
     * drives it: the Add button, then one input at a time.
     *
     * Deliberately not fillForm(), which replaces a repeater's state
     * wholesale and would let a row through without the values the Add
     * button fills in for it.
     */
    public function test_an_expense_entered_through_the_form_persists_every_field_and_reprices(): void
    {
        $this->seedPermissions();
        $journey = $this->luxor();
        $admin = $this->adminWith('content.view', 'content.update', 'journey_pricing.view', 'journey_pricing.update');

        $form = Livewire::actingAs($admin, 'admin')->test(EditJourney::class, ['record' => $journey->id])->assertSuccessful();

        $add = TestAction::make('add')->schemaComponent('expense_editor');
        $form->callAction($add)->callAction($add);

        $uuids = array_keys($form->get('data')['expense_editor']);
        $this->assertCount(5, $uuids, 'Three configured expenses and the two just added.');
        [$entry, $extra] = array_slice($uuids, 3);

        // A mandatory site entry, typed field by field.
        $form->set("data.expense_editor.$entry.label.en", 'Site entry')
            ->set("data.expense_editor.$entry.cost_egp", '450.00')
            ->set("data.expense_editor.$entry.basis", 'per_traveler')
            ->set("data.expense_editor.$entry.kind", JourneyExtras::MANDATORY);

        // A customer extra, whose charge only exists once the kind says so.
        $form->set("data.expense_editor.$extra.label.en", 'Felucca ride')
            ->set("data.expense_editor.$extra.cost_egp", '600.00')
            ->set("data.expense_editor.$extra.kind", JourneyExtras::OPTIONAL)
            ->set("data.expense_editor.$extra.basis", 'per_booking')
            ->set("data.expense_editor.$extra.selling_price_usd", '25.00');

        // The preview has already recalculated from the unsaved rows: two
        // travellers now cost 6000 of car, 5000 of permits, 1000 of lunch,
        // 3000 of guide and 900 of site entry — 15 900 EGP at 50 to the
        // dollar, sold at 35% over, which is 215.00 a head. The extra is
        // nobody's choice yet and so is in neither figure.
        $form->assertSee('$215.00');

        $form->call('save')->assertHasNoFormErrors();

        $fresh = $journey->fresh();

        $saved = collect($fresh->operating_cost_items)->firstWhere('label.en', 'Site entry');
        $this->assertSame(['per_traveler', '450.00', 'both', true], [$saved['basis'], $saved['cost_egp'], $saved['applicability'], $saved['enabled']]);
        $this->assertMatchesRegularExpression('/^item_[a-z0-9]{12}$/', $saved['key'], 'The Add button assigns an identity the owner never types.');
        $this->assertArrayNotHasKey('selling_price_usd', $saved, 'A mandatory expense carries no customer charge.');

        $option = collect($fresh->booking_options)->firstWhere('label.en', 'Felucca ride');
        $this->assertSame(['per_booking', '600.00', '25.00', true], [$option['basis'], $option['cost_egp'], $option['selling_price_usd'], $option['enabled']]);

        // Reopening the form hydrates both rows into the state the inputs
        // are bound to. Asserted on that state rather than on the markup,
        // because a Livewire-bound input carries no value attribute of its
        // own — and the preview comes back at the same figure.
        $reopened = Livewire::actingAs($admin, 'admin')
            ->test(EditJourney::class, ['record' => $fresh->id])
            ->assertSuccessful()
            ->assertSee('$215.00');

        $hydrated = collect($reopened->get('data')['expense_editor']);
        $row = fn (string $name): array => $hydrated->firstWhere('label.en', $name) ?? [];

        // Loosely, on the amounts: a numeric input hydrates the stored
        // '450.00' as a number for the browser to put in the box. What is
        // stored is asserted exactly, above.
        $this->assertEquals(
            ['450.00', 'per_traveler', JourneyExtras::MANDATORY, true],
            array_map(fn (string $field): mixed => $row('Site entry')[$field] ?? null, ['cost_egp', 'basis', 'kind', 'enabled']),
        );
        $this->assertEquals(
            ['600.00', '25.00', 'per_booking', JourneyExtras::OPTIONAL, true],
            array_map(fn (string $field): mixed => $row('Felucca ride')[$field] ?? null, ['cost_egp', 'selling_price_usd', 'basis', 'kind', 'enabled']),
        );

        $offered = collect(app(JourneyExtras::class)->publicOptions($fresh))->firstWhere('key', $option['key']);
        $this->assertSame(['Felucca ride', true, '25.00', 'per_booking'], [$offered['label'], $offered['available'], $offered['price'], $offered['basis']]);

        // And the extra reaches a real quote at that charge: 430.00 for the
        // party, plus 25.00 once for the booking.
        $this->assertSame(
            '455.00',
            app(JourneyBookingPricing::class)->quote($fresh, now()->addDays(10), 2, selectedOptions: [$option['key']])->total,
        );
    }

    public function test_disabling_an_expense_through_the_form_takes_it_out_of_the_price(): void
    {
        $this->seedPermissions();
        $journey = $this->luxor();
        $admin = $this->adminWith('content.view', 'content.update', 'journey_pricing.view', 'journey_pricing.update');

        $rows = app(JourneyExtras::class)->editorRows(['operating_cost_items' => $journey->operating_cost_items]);
        $rows[1]['enabled'] = false;

        Livewire::actingAs($admin, 'admin')->test(EditJourney::class, ['record' => $journey->id])
            ->fillForm(['expense_editor' => $rows])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse(collect($journey->fresh()->operating_cost_items)->firstWhere('key', 'lunch')['enabled']);
        // The 500 EGP a head it used to add is gone from the quote: 14 000
        // of cost rather than 15 000.
        $this->assertSame('189.00', app(JourneyCostPricing::class)->price($journey->fresh(), JourneyBookingType::Private, 2)->adultPriceUsd);
    }

    public function test_deleting_an_extra_preserves_its_historical_snapshot_and_other_translations(): void
    {
        $this->freezeTime();
        $this->seedPermissions();
        $journey = $this->luxor();
        $labels = ['en' => 'Boat ride', 'ar' => 'رحلة بالقارب', 'fr' => 'Promenade en bateau'];
        $journey->update(['booking_options' => [[...$this->item('boat', '100'), 'label' => $labels, 'selling_price_usd' => '10.00']]]);
        $admin = $this->adminWith('content.view', 'content.update', 'journey_pricing.view', 'journey_pricing.update');
        $token = $this->postJson('/api/public/journeys/'.$journey->slug.'/price-quote', [
            'travel_date' => now()->addDays(10)->toDateString(),
            'booking_type' => 'private',
            'adults_count' => 2,
            'selected_options' => ['boat'],
        ])->assertOk()->json('data.quote_token');
        $booking = app(CreateJourneyBooking::class)->handle([
            'journey_id' => $journey->id,
            'quote_token' => $token,
            'travel_date' => now()->addDays(10)->toDateString(),
            'booking_type' => 'private',
            'adults_count' => 2,
            'full_name' => 'TEST ONLY Deleted Extra',
            'phone_country_code' => '+1',
            'phone_number' => '2025550123',
            'selected_options' => ['boat'],
        ]);
        $snapshot = $booking->fresh()->original_price_breakdown;

        $form = Livewire::actingAs($admin, 'admin')->test(EditJourney::class, ['record' => $journey->id]);
        $form->set('data.passenger_markups.2', '30')->call('save')->assertHasNoFormErrors();
        $this->assertEqualsCanonicalizing($labels, $journey->fresh()->booking_options[0]['label']);

        $rows = $form->get('data')['expense_editor'];
        $extra = array_key_last($rows);
        $form->callAction(TestAction::make('delete')->schemaComponent('expense_editor')->arguments(['item' => $extra]))
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([], $journey->fresh()->booking_options);
        $this->assertCount(3, $journey->fresh()->operating_cost_items);
        $this->assertSame($snapshot, $booking->fresh()->original_price_breakdown);
    }

    public function test_invalid_expense_inputs_are_refused_without_changing_saved_prices(): void
    {
        $this->seedPermissions();
        $journey = $this->luxor();
        $savedItems = $journey->fresh()->operating_cost_items;
        $admin = $this->adminWith('content.view', 'content.update', 'journey_pricing.view', 'journey_pricing.update');
        $form = Livewire::actingAs($admin, 'admin')->test(EditJourney::class, ['record' => $journey->id]);
        $row = array_key_first($form->get('data')['expense_editor']);

        $form->set("data.expense_editor.$row.label.en", '')
            ->set("data.expense_editor.$row.cost_egp", '-1')
            ->set("data.expense_editor.$row.kind", JourneyExtras::OPTIONAL)
            ->set("data.expense_editor.$row.selling_price_usd", null)
            ->set('data.passenger_markups.2', '-1')
            ->call('save')
            ->assertHasFormErrors([
                "expense_editor.$row.label.en" => 'required',
                "expense_editor.$row.cost_egp" => 'min',
                "expense_editor.$row.selling_price_usd" => 'required',
                'passenger_markups.2' => 'min',
            ]);

        $this->assertSame($savedItems, $journey->fresh()->operating_cost_items);
        $this->assertSame('35.00', $journey->fresh()->passenger_markups[2]);
    }

    public static function newBookingBoundaryParties(): array
    {
        return [
            'twelve adults' => [12, []],
            'thirteen adults' => [13, []],
            'twenty four adults' => [24, []],
            'one hundred adults' => [100, []],
            'twelve including infant' => [11, ['children_count' => 0, 'young_children_count' => 1]],
            'thirteen including infant' => [12, ['children_count' => 0, 'young_children_count' => 1]],
            'thirteen with legacy ages' => [12, ['children' => [['age' => 1]]]],
        ];
    }

    #[DataProvider('newBookingBoundaryParties')]
    public function test_larger_parties_are_unpriced_inquiries_without_a_signed_price(int $adults, array $children): void
    {
        $this->freezeTime();
        $journey = $this->luxor();
        $journey->update(['minibus_cost_egp' => '14000', 'passenger_markups' => array_fill(1, 16, '25')]);
        $party = [
            'travel_date' => now()->addDays(10)->toDateString(),
            'booking_type' => 'group',
            'adults_count' => $adults,
            ...$children,
        ];
        $count = $adults + ($children['young_children_count'] ?? count($children['children'] ?? []));
        $pending = $count > 12;
        $quote = $this->postJson('/api/public/journeys/'.$journey->slug.'/price-quote', $party)
            ->assertOk()->assertJsonPath('data.price_on_request', $pending);
        if ($pending) {
            $quote->assertJsonPath('data.total', null)->assertJsonPath('data.quote_token', null);
        }
        $this->postJson('/api/public/journey-bookings', [
            ...$party,
            'journey_id' => $journey->id,
            'full_name' => 'TEST ONLY Boundary',
            'phone_country_code' => '+1',
            'phone_number' => '2025550123',
            'quote_token' => $quote->json('data.quote_token'),
        ])->assertCreated()->assertJsonPath('data.price.price_on_request', $pending);

        $booking = $journey->bookings()->sole();
        $this->assertSame($count, $booking->total_travellers);
        $this->assertSame($quote->json('data.total'), $booking->original_price_amount);
        if ($pending) {
            $this->assertNull($booking->markup_percentage_used);
            $this->assertNull($booking->operating_cost_egp);
            $this->assertNull($booking->vehicle_category);
            $this->assertSame('manual_group_pricing', $booking->original_price_breakdown['pricing_pending_reason']);
        }
        $this->assertSame(range(1, 12), array_column(app(JourneyCostPricing::class)->bookableSizes($journey), 'travelerCount'));
        $this->assertSame('25.00', $journey->fresh()->passenger_markups[13]);
    }

    public function test_admin_can_record_a_larger_party_as_an_unpriced_request(): void
    {
        $this->freezeTime();
        $this->seedPermissions();
        $journey = $this->luxor();
        $form = Livewire::actingAs($this->journeyAdmin(), 'admin')->test(\App\Filament\Resources\JourneyBookingResource\Pages\CreateJourneyBooking::class)
            ->fillForm([
                'journey_id' => $journey->id,
                'travel_date' => now()->addDays(10)->toDateString(),
                'booking_type' => 'group',
                'adults_count' => 9,
                'full_name' => 'TEST ONLY Admin Inquiry',
                'phone_country_code' => '+1',
                'phone_number' => '2025550123',
            ])->call('create')->assertHasFormErrors(['travel_date']);

        $form->set('data.adults_count', 100)->call('create')->assertHasNoFormErrors();

        $booking = $journey->bookings()->sole();
        $this->assertSame(100, $booking->adults_count);
        $this->assertNull($booking->original_price_amount);
    }

    public static function historicalPartySizes(): array
    {
        return [[13], [14], [15], [16]];
    }

    #[DataProvider('historicalPartySizes')]
    public function test_historical_larger_parties_can_be_requoted_without_rewriting_records(int $count): void
    {
        $this->freezeTime();
        $journey = $this->luxor();
        $journey->update(['minibus_cost_egp' => '14000', 'passenger_markups' => array_fill(1, 16, '25')]);
        $booking = JourneyBooking::factory()->travellingOn(now()->addDays(10)->toDateString())->create([
            'journey_id' => $journey->id,
            'booking_type' => JourneyBookingType::Group,
            'adults_count' => $count,
        ]);
        $booking->refresh();
        $before = $booking->getRawOriginal();

        $quote = app(JourneyBookingPricing::class)->requote($booking);

        $this->assertSame($count, $quote->travelerCount);
        $this->assertSame($before, $booking->fresh()->getRawOriginal());
        $this->assertSame('25.00', $journey->fresh()->passenger_markups[$count]);
    }

    // ── Party sizes the pricing form configures ──────────────────────────

    public function test_the_pricing_form_configures_one_to_twelve_travellers_only(): void
    {
        $this->seedPermissions();
        $journey = $this->luxor();
        $admin = $this->adminWith('content.view', 'content.update', 'journey_pricing.view', 'journey_pricing.update');

        $html = Livewire::actingAs($admin, 'admin')
            ->test(EditJourney::class, ['record' => $journey->id])
            ->assertSuccessful()
            ->html();

        foreach (range(1, 12) as $count) {
            $this->assertStringContainsString('data.passenger_markups.'.$count.'"', $html);
        }

        // No input, and no section heading offering one, above twelve.
        foreach (range(13, (int) config('journeys.party.group_max')) as $count) {
            $this->assertStringNotContainsString('data.passenger_markups.'.$count.'"', $html);
            $this->assertStringNotContainsString(__('journey_setup.travelers_count', ['count' => $count]), $html);
        }
    }

    /**
     * Taking the 13–16 section off the form must not quietly delete what a
     * larger party was already priced at, and must not price one that never
     * was: the markups above twelve are carried through a save untouched.
     */
    public function test_a_party_above_twelve_keeps_the_markup_it_was_priced_at_and_gains_none(): void
    {
        $this->seedPermissions();
        $configured = $this->luxor();
        $configured->update([
            'minibus_cost_egp' => '14000',
            // Replace, not spread: a spread would renumber the traveller
            // counts from zero and price a party of nobody.
            'passenger_markups' => array_replace($configured->passenger_markups, [14 => '18.00']),
        ]);
        $unconfigured = $this->luxor();
        $unconfigured->update(['minibus_cost_egp' => '14000']);

        $admin = $this->adminWith('content.view', 'content.update', 'journey_pricing.view', 'journey_pricing.update');

        foreach ([$configured, $unconfigured] as $journey) {
            Livewire::actingAs($admin, 'admin')->test(EditJourney::class, ['record' => $journey->id])
                // set(), not fillForm(): the browser changes one state path
                // and leaves the rest of the form alone, while fillForm()
                // drops every numeric key it was not handed — which is
                // exactly the key this test is about.
                ->set('data.passenger_markups.2', '30')
                ->call('save')
                ->assertHasNoFormErrors();
        }

        $this->assertSame('18.00', $configured->fresh()->passenger_markups[14]);
        $this->assertTrue(app(JourneyCostPricing::class)->canPrice($configured->fresh(), JourneyBookingType::Group, 14));

        // A journey the owner never priced for fourteen is still refused,
        // rather than picking up a markup by passing through the form.
        $this->assertArrayNotHasKey(14, $unconfigured->fresh()->passenger_markups);
        $this->assertFalse(app(JourneyCostPricing::class)->canPrice($unconfigured->fresh(), JourneyBookingType::Group, 14));
    }
}
