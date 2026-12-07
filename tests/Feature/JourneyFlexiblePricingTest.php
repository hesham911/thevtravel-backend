<?php

namespace Tests\Feature;

use App\Actions\Journeys\AssignBookingToDeparture;
use App\Actions\Journeys\CreateJourneyBooking;
use App\Actions\Journeys\CreateJourneyDeparture;
use App\Enums\Journeys\JourneyBookingType;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Filament\Resources\JourneyResource\Pages\EditJourney;
use App\Models\Journey;
use App\Models\Page;
use App\Services\Journeys\JourneyBookingPricing;
use App\Services\Journeys\JourneyCatalogue;
use App\Services\Journeys\JourneyCostPricing;
use App\Services\Journeys\JourneyDepartureCosting;
use App\Services\Journeys\JourneyPublication;
use App\Support\Journeys\JourneyPreview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

class JourneyFlexiblePricingTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    private function option(string $key, ?string $cost, string $basis = 'per_traveler'): array
    {
        return ['key' => $key, 'label' => ['en' => $key], 'basis' => $basis, 'cost_egp' => $cost, 'enabled' => true, 'applicability' => 'both', 'selling_price_usd' => '25.00'];
    }

    public function test_selected_option_changes_quote_and_is_immutable_in_booking_snapshot(): void
    {
        $this->seedPermissions();
        $journey = $this->publishedJourney();
        $journey->update(['booking_options' => [$this->option('gem', '1000'), $this->option('tahrir', '500')], 'option_required' => true]);
        $pricing = app(JourneyBookingPricing::class);
        $gem = $pricing->quote($journey, now()->addDays(10), 4, [], JourneyBookingType::Group, 'gem');
        $tahrir = $pricing->quote($journey, now()->addDays(10), 4, [], JourneyBookingType::Group, 'tahrir');
        $this->assertSame('150.00', $gem->baseAdultPrice);
        $this->assertSame('700.00', $gem->total);
        $this->assertSame('150.00', $tahrir->baseAdultPrice);
        $this->assertSame('700.00', $tahrir->total);
        $booking = app(CreateJourneyBooking::class)->handle([
            'journey_id' => $journey->id, 'full_name' => 'Demo only', 'phone_country_code' => '+20', 'phone_number' => '1012345678',
            'travel_date' => now()->addDays(10)->toDateString(), 'adults_count' => 4, 'booking_type' => 'group', 'selected_option' => 'gem',
        ], $this->journeyAdmin());
        $snapshot = $booking->fresh()->original_price_breakdown;
        $this->assertSame('gem', $snapshot['selected_option']);
        $journey->update(['booking_options' => [[...$this->option('gem', '3000'), 'selling_price_usd' => '50.00'], $this->option('tahrir', '500')]]);
        $this->assertSame($snapshot, $booking->fresh()->original_price_breakdown);
        $this->assertSame('800.00', $pricing->quote($journey->fresh(), now()->addDays(10), 4, [], JourneyBookingType::Group, 'gem')->total);
    }

    public function test_missing_required_or_unknown_option_is_refused(): void
    {
        $journey = $this->publishedJourney();
        $journey->update(['booking_options' => [$this->option('gem', '1000')], 'option_required' => true]);
        foreach ([null, 'forged'] as $selection) {
            try {
                app(JourneyBookingPricing::class)->quote($journey, now()->addDays(10), 4, [], JourneyBookingType::Group, $selection);
                $this->fail('An invalid option must not be quoted.');
            } catch (JourneyBookingException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
        }
    }

    public function test_cost_bases_use_the_actual_party_and_preserve_approved_discounts(): void
    {
        $journey = $this->publishedJourney();
        $journey->update(['operating_cost_items' => [...$journey->operating_cost_items ?? [],
            $this->option('tickets', '100', 'per_traveler'), $this->option('adult', '200', 'per_adult'),
            $this->option('child', '50', 'per_child'), $this->option('booking', '500', 'per_booking'), $this->option('departure', '1000', 'per_departure'),
        ]]);
        $quote = app(JourneyBookingPricing::class)->quote($journey, now()->addDays(10), 2, [['age' => 7], ['age' => 2]], JourneyBookingType::Group);
        $this->assertSame('26350.00', $quote->operating->totalCostEgp);
        $this->assertSame('165.00', $quote->baseAdultPrice);
        $this->assertSame('412.50', $quote->total);
        $this->assertTrue($quote->isLossMaking());
    }

    public function test_category_counts_preserve_per_child_and_per_adult_operating_costs(): void
    {
        $journey = $this->publishedJourney();
        $journey->update(['operating_cost_items' => [...$journey->operating_cost_items ?? [],
            $this->option('tickets', '100', 'per_traveler'), $this->option('adult', '200', 'per_adult'),
            $this->option('child', '50', 'per_child'), $this->option('booking', '500', 'per_booking'), $this->option('departure', '1000', 'per_departure'),
        ]]);

        $quote = app(JourneyBookingPricing::class)->quote($journey, now()->addDays(10), 2, [], JourneyBookingType::Group, childrenCount: 1, youngChildrenCount: 1);

        $this->assertSame('26350.00', $quote->operating->totalCostEgp);
        $this->assertSame('165.00', $quote->baseAdultPrice);
        $this->assertSame('412.50', $quote->total);
    }

    #[DataProvider('restrictedCategoryParties')]
    public function test_category_counts_do_not_bypass_activity_minimum_ages(int $minimumAge, int $children, int $youngChildren): void
    {
        $journey = $this->publishedJourney();
        $journey->update(['activity_policy' => ['minimum_age' => $minimumAge, 'behavior' => 'mandatory']]);

        $this->expectException(JourneyBookingException::class);

        app(JourneyBookingPricing::class)->quote($journey, now()->addDays(10), 1, [], JourneyBookingType::Private, childrenCount: $children, youngChildrenCount: $youngChildren);
    }

    public static function restrictedCategoryParties(): array
    {
        return [
            'child band straddles minimum' => [8, 1, 0],
            'under fives not eligible' => [5, 0, 1],
        ];
    }

    public function test_catalogue_sort_includes_additive_expenses_and_required_choices(): void
    {
        $first = $this->publishedJourney();
        $second = $this->publishedJourney();
        $first->update(['booking_options' => [$this->option('expensive', '5000')], 'option_required' => true]);
        $second->update(['operating_cost_items' => [...$second->operating_cost_items ?? [], $this->option('boat', '100')]]);
        $rows = app(JourneyCatalogue::class)->paginate(sort: 'price-asc');
        $this->assertSame([$first->id, $second->id], $rows->pluck('id')->all());
        $this->assertSame('113.00', app(JourneyCostPricing::class)->lowestAdultPrice($first));
    }

    public function test_invalid_cost_basis_cannot_be_saved(): void
    {
        $journey = $this->publishedJourney();
        $this->expectException(ValidationException::class);
        $journey->update(['operating_cost_items' => [...$journey->operating_cost_items ?? [], $this->option('bad', '100', 'guessed')]]);
    }

    /**
     * Replaces a test that asserted a balloon-shaped blocker on the slug
     * `luxor-balloon-tour-from-hurghada`, requiring an expense whose key was
     * the literal string `balloon`.
     *
     * It encoded two things the business model forbids. Commercial
     * requirements followed from a journey's identity, so an administrator
     * creating their own balloon journey got none of the protection and the
     * seeded one could never be published at all — expense keys are opaque
     * and system-assigned, and no screen can produce the literal `balloon`.
     * The requirement itself is real and is kept, stated generically: a
     * policy that restricts an activity must say which expense that activity
     * is, and that expense must be sellable.
     */
    public function test_a_restricted_activity_must_be_identified_and_sellable_whatever_the_journey_is_called(): void
    {
        $publication = app(JourneyPublication::class);
        $policy = ['required' => true, 'behavior' => 'mandatory', 'eligibility' => 'Approved', 'weather' => 'Approved', 'cancellation' => 'Approved', 'approved' => true];

        // The slug carries no commercial meaning: the journey the old rule
        // singled out is blocked and released on exactly the same terms as
        // any other.
        foreach (['luxor-balloon-tour-from-hurghada', 'some-journey-an-owner-invented'] as $slug) {
            $journey = $this->publishedJourney();
            $journey->update(['slug' => $slug]);

            // Policy complete, but nothing says which expense it restricts.
            $journey->update(['activity_policy' => $policy]);
            $this->assertContains(__('journey_setup.activity_item_missing'), $publication->blockers($journey->fresh()));

            $configured = $journey->operating_cost_items;

            // Named, but the expense does not exist.
            $journey->update(['activity_policy' => [...$policy, 'item_key' => 'item_flight']]);
            $this->assertContains(__('journey_setup.activity_item_missing'), $publication->blockers($journey->fresh()));

            // Named and present, but unpriced: still not sellable.
            $journey->update(['operating_cost_items' => [...$configured, $this->option('item_flight', null, 'per_traveler')]]);
            $this->assertContains(__('journey_setup.activity_item_missing'), $publication->blockers($journey->fresh()));

            // Named, present and priced.
            $journey->update(['operating_cost_items' => [...$configured, $this->option('item_flight', '1000', 'per_traveler')]]);
            $journey = $journey->fresh();
            $this->assertNotContains(__('journey_setup.activity_item_missing'), $publication->blockers($journey));

            // Renaming the expense cannot detach the policy from it: the
            // association is the stable key, never the name.
            $renamed = array_map(
                fn (array $item): array => $item['key'] === 'item_flight' ? [...$item, 'label' => ['en' => 'Sunrise flight']] : $item,
                $journey->operating_cost_items,
            );
            $journey->update(['operating_cost_items' => $renamed]);
            $this->assertNotContains(__('journey_setup.activity_item_missing'), $publication->blockers($journey->fresh()));

            // An activity sold as a customer choice is looked for among the
            // choices, not among the mandatory expenses.
            $journey->update(['activity_policy' => [...$policy, 'behavior' => 'optional', 'item_key' => 'item_flight']]);
            $this->assertContains(__('journey_setup.activity_item_missing'), $publication->blockers($journey->fresh()));

            // Moved, not copied: one enabled key may only be configured
            // once across the lists, which is what makes it identity.
            $journey->update(['operating_cost_items' => $configured, 'booking_options' => [$this->option('item_flight', '1000')]]);
            $this->assertNotContains(__('journey_setup.activity_item_missing'), $publication->blockers($journey->fresh()));
        }
    }

    /**
     * An age limit on an activity the customer CHOOSES binds the parties who
     * chose it and nobody else.
     *
     * This path used to be reachable only by an extra whose key was the
     * literal string `balloon`, so every other restricted activity an
     * administrator configured silently carried no age restriction at all —
     * a safety rule that applied to one seeded journey. The association is
     * now the policy's own `item_key`, and the rule applies wherever a
     * policy names an activity.
     */
    public function test_an_optional_restricted_activity_binds_only_the_parties_who_chose_it(): void
    {
        $journey = $this->publishedJourney();
        $journey->update([
            'booking_options' => [$this->option('item_flight', '1000'), $this->option('item_lunch', '200')],
            'activity_policy' => ['minimum_age' => 8, 'behavior' => 'optional', 'item_key' => 'item_flight'],
        ]);
        $journey = $journey->fresh();
        $pricing = app(JourneyBookingPricing::class);
        // Three adults and the child make four travellers, the smallest party
        // a Group booking may have: a smaller one is refused on size before
        // the age restriction is ever consulted.
        $child = [['age' => 7]];

        // Nothing chosen, and a choice that is not the restricted activity:
        // the limit does not apply.
        $this->assertNotNull($pricing->quote($journey, now()->addDays(10), 3, $child, JourneyBookingType::Group)->total);
        $this->assertNotNull($pricing->quote($journey, now()->addDays(10), 3, $child, JourneyBookingType::Group, ['item_lunch'])->total);

        // The restricted activity, with a traveller below the approved age.
        $this->expectException(JourneyBookingException::class);
        $pricing->quote($journey, now()->addDays(10), 3, $child, JourneyBookingType::Group, ['item_flight']);
    }

    /** An old enough party may choose the same restricted activity. */
    public function test_an_eligible_party_may_choose_a_restricted_activity(): void
    {
        $journey = $this->publishedJourney();
        $journey->update([
            'booking_options' => [$this->option('item_flight', '1000')],
            'activity_policy' => ['minimum_age' => 8, 'behavior' => 'optional', 'item_key' => 'item_flight'],
        ]);

        $quote = app(JourneyBookingPricing::class)->quote($journey->fresh(), now()->addDays(10), 3, [['age' => 9]], JourneyBookingType::Group, ['item_flight']);

        $this->assertNotNull($quote->total);
        $this->assertSame(['item_flight'], $quote->requestedExtras);
    }

    /**
     * The catalogue's SQL predicate and the PHP one must answer the same
     * question. They are two implementations of one rule — the second exists
     * only because the catalogue prices and sorts in the database — so a
     * change to either that is not made to the other is caught here rather
     * than by a visitor seeing a journey nobody may sell.
     */
    #[DataProvider('commercialPolicies')]
    public function test_catalogue_sql_and_php_agree_on_commercial_availability(array $policy, array $options, bool $sellable): void
    {
        $journey = $this->publishedJourney();
        $journey->update(['activity_policy' => $policy, 'booking_options' => $options]);
        $journey = $journey->fresh();

        $this->assertSame($sellable, app(JourneyPublication::class)->commercialBlockers($journey) === []);
        $this->assertSame(
            $sellable,
            app(JourneyCostPricing::class)->lowestAdultPrice($journey) !== null,
        );

        $listed = Journey::query()->published()->whereRaw(JourneyPublication::commercialSql())->pluck('id')->all();
        $this->assertSame($sellable, in_array($journey->id, $listed, true));
    }

    public static function commercialPolicies(): array
    {
        $complete = ['required' => true, 'behavior' => 'optional', 'eligibility' => 'Approved', 'weather' => 'Approved', 'cancellation' => 'Approved', 'approved' => true, 'item_key' => 'item_flight'];
        $offer = ['key' => 'item_flight', 'label' => ['en' => 'Flight'], 'basis' => 'per_traveler', 'cost_egp' => '1000.00', 'enabled' => true, 'applicability' => 'both', 'selling_price_usd' => '25.00'];

        return [
            'no policy at all' => [[], [], true],
            'paused by the operator' => [['unavailable' => true], [], false],
            'approval required, nothing configured' => [['required' => true], [], false],
            'approval required, not yet approved' => [[...$complete, 'approved' => false], [$offer], false],
            'approval required, activity unnamed' => [array_diff_key($complete, ['item_key' => null]), [$offer], false],
            'approval required, activity disabled' => [$complete, [[...$offer, 'enabled' => false]], false],
            'approval required, activity unpriced' => [$complete, [[...$offer, 'cost_egp' => null]], false],
            'approval required, no customer charge' => [$complete, [[...$offer, 'selling_price_usd' => null]], false],
            'approval required and complete' => [$complete, [$offer], true],
        ];
    }

    public function test_legal_content_requires_approval_of_the_current_text(): void
    {
        $page = Page::factory()->create(['key' => 'privacy-policy', 'status' => 'published']);
        $this->getJson('/api/public/pages/privacy-policy')->assertNotFound();
        $page->forceFill(['legal_approved_hash' => $page->legalContentHash()])->save();
        $this->getJson('/api/public/pages/privacy-policy')->assertOk();
        $page->sections()->create(['section_key' => 'content', 'data' => ['body' => ['en' => 'Changed text']], 'status' => 'published']);
        $this->getJson('/api/public/pages/privacy-policy')->assertNotFound();
    }

    public function test_public_quote_binds_the_validated_option_and_detects_changed_costs_even_when_rounding_hides_the_change(): void
    {
        $journey = $this->publishedJourney();
        $journey->update(['booking_options' => [$this->option('gem', '1000'), $this->option('tahrir', '1000')], 'option_required' => true]);
        $party = ['travel_date' => now()->addDays(10)->toDateString(), 'adults_count' => 4, 'booking_type' => 'group', 'selected_option' => 'gem'];
        $quote = $this->postJson('/api/public/journeys/'.$journey->slug.'/price-quote', $party)->assertOk()->json('data');
        $payload = [...$party, 'journey_id' => $journey->id, 'full_name' => 'TEST ONLY Option', 'phone_country_code' => '+1', 'phone_number' => '2025550123', 'quote_token' => $quote['quote_token']];
        $this->postJson('/api/public/journey-bookings', [...$payload, 'selected_option' => 'tahrir'])->assertStatus(409);
        $journey->update(['booking_options' => [$this->option('gem', '1000.01'), $this->option('tahrir', '1000')]]);
        $this->postJson('/api/public/journey-bookings', $payload)->assertStatus(409);
        $this->assertDatabaseCount('journey_bookings', 0);
        $this->postJson('/api/public/journeys/'.$journey->slug.'/price-quote', [...$party, 'selected_option' => 'forged'])->assertUnprocessable();
    }

    public function test_approved_activity_age_and_operator_unavailability_are_enforced_by_the_quote(): void
    {
        $journey = $this->publishedJourney();
        $journey->update(['operating_cost_items' => [...$journey->operating_cost_items ?? [], $this->option('balloon', '1000')], 'activity_policy' => [
            'minimum_age' => 8, 'behavior' => 'mandatory', 'unavailable' => false,
        ]]);
        try {
            app(JourneyBookingPricing::class)->quote($journey, now()->addDays(10), 2, [['age' => 7]], JourneyBookingType::Private);
            $this->fail('An approved minimum age must be enforced.');
        } catch (JourneyBookingException) {
            $this->assertTrue(true);
        }
        $journey->update(['activity_policy' => ['unavailable' => true]]);
        $this->assertNull(app(JourneyCostPricing::class)->lowestAdultPrice($journey));
        $available = $this->publishedJourney();
        $available->update(['operating_cost_items' => [...$available->operating_cost_items ?? [], $this->option('tickets', '5000')]]);
        $this->assertSame([$available->id, $journey->id], app(JourneyCatalogue::class)->paginate(sort: 'price-asc')->pluck('id')->all());
        $this->assertSame([$available->id, $journey->id], app(JourneyCatalogue::class)->paginate(sort: 'price-desc')->pluck('id')->all());
    }

    public function test_content_editor_cannot_write_expenses_through_a_forged_form_state(): void
    {
        $this->seedPermissions();
        $journey = $this->publishedJourney();
        $editor = $this->adminWith('content.view', 'content.update');
        $configured = array_column($journey->operating_cost_items, 'cost_egp', 'key');
        Livewire::actingAs($editor, 'admin')->test(EditJourney::class, ['record' => $journey->id])
            ->fillForm([
                'expense_editor' => [[...$this->option('forged', '100'), 'kind' => 'mandatory']],
                'option_required' => true,
            ])
            ->call('save')->assertHasNoFormErrors();
        // The forgery changes nothing: the journey's expenses are exactly
        // what they were, with no row added.
        $this->assertSame($configured, array_column($journey->fresh()->operating_cost_items, 'cost_egp', 'key'));
        $this->assertFalse($journey->fresh()->option_required);
    }

    public function test_forward_only_pricing_migration_refuses_to_drop_configuration(): void
    {
        $migration = require database_path('migrations/2026_11_25_065303_add_flexible_pricing_to_journeys_table.php');
        try {
            $migration->down();
            $this->fail('Rollback must retain configured expenses.');
        } catch (\RuntimeException) {
            $this->assertTrue(Schema::hasColumns('journeys', ['operating_cost_items', 'booking_options', 'activity_policy']));
        }
    }

    /**
     * A departure's estimate is a budget, so the shared expenses come from
     * the journey's CURRENT configuration. The extras a booking was sold,
     * however, are facts about that agreement, and they come from the
     * booking's own immutable snapshot.
     *
     * Before this, both sides were resolved against the current
     * configuration: changing the charge on a choice an arranged departure's
     * bookings had taken moved its cost retrospectively, and disabling or
     * deleting that choice destroyed the estimate altogether — the departure
     * reported "cannot be estimated" for an operation already on the road.
     */
    public function test_departure_estimate_reads_chosen_extras_from_each_booking_snapshot(): void
    {
        $this->seedPermissions();
        $admin = $this->journeyAdmin();
        $journey = $this->publishedJourney();
        $journey->update(['booking_options' => [$this->option('item_museum', '1000', 'per_traveler')]]);

        $departure = app(CreateJourneyDeparture::class)->handle($admin, $journey, now()->addDays(10)->toDateString());
        $booking = app(CreateJourneyBooking::class)->handle([
            'journey_id' => $journey->id, 'full_name' => 'TEST ONLY Snapshot', 'phone_country_code' => '+1', 'phone_number' => '2025550123',
            'travel_date' => now()->addDays(10)->toDateString(), 'adults_count' => 4, 'booking_type' => 'group',
            'selected_options' => ['item_museum'],
        ], $admin);
        app(AssignBookingToDeparture::class)->handle($admin, $departure, $booking);

        // 9 000 microbus + 4 x 3 000 permits and lunch + 3 000 guide once for
        // the departure + 4 x 1 000 museum.
        $agreed = app(JourneyDepartureCosting::class)->for($departure->fresh())->estimatedCostEgp;
        $this->assertSame('28000.00', $agreed);

        foreach ([
            'the charge changed' => [$this->option('item_museum', '7777', 'per_traveler')],
            'the choice was disabled' => [[...$this->option('item_museum', '1000', 'per_traveler'), 'enabled' => false]],
            'the choice was removed' => [],
        ] as $situation => $options) {
            $journey->update(['booking_options' => $options]);

            $this->assertSame(
                $agreed,
                app(JourneyDepartureCosting::class)->for($departure->fresh())->estimatedCostEgp,
                "An arranged departure must keep its costed extras after $situation.",
            );
        }
    }

    public function test_merged_departure_counts_departure_expenses_once_and_booking_expenses_for_each_booking(): void
    {
        $this->seedPermissions();
        $journey = $this->publishedJourney();
        $journey->update(['operating_cost_items' => [...$journey->operating_cost_items ?? [], $this->option('boat', '1000', 'per_departure'), $this->option('booking_fee', '500', 'per_booking')]]);
        $departure = app(CreateJourneyDeparture::class)->handle($this->journeyAdmin(), $journey, now()->addDays(10)->toDateString());
        foreach ([1, 2] as $number) {
            $booking = app(CreateJourneyBooking::class)->handle([
                'journey_id' => $journey->id, 'full_name' => 'TEST ONLY '.$number, 'phone_country_code' => '+1', 'phone_number' => '2025550123',
                'travel_date' => now()->addDays(10)->toDateString(), 'adults_count' => 4, 'booking_type' => 'group',
            ], $this->journeyAdmin());
            app(AssignBookingToDeparture::class)->handle($this->journeyAdmin(), $departure, $booking);
        }
        $economics = app(JourneyDepartureCosting::class)->for($departure->fresh());
        $this->assertSame('38000.00', $economics->estimatedCostEgp);
        $this->assertSame('760.00', $economics->estimatedCostUsd());
        $this->recordDepartureExpense($departure->fresh(), 'Site permits', '20000.00', ['egp_per_usd' => '50.0000']);
        $this->recordDepartureExpense($departure->fresh(), 'Meals', '4000.00');
        $this->recordDepartureExpense($departure->fresh(), 'Boat hire', '2000.00');
        // What was really paid, itemised, which is its own figure and not the
        // estimate: 20 000 permits + 4 000 meals + 2 000 boat. There is no
        // vehicle line and no guide line, because both are agreed EGP fees on
        // the departure and recording them again here would subtract the same
        // money twice.
        $this->assertSame('26000.00', $departure->fresh()->actualExpensesEgp());
    }

    public function test_saved_draft_preview_is_scoped_expires_and_never_enables_booking(): void
    {
        $journey = $this->publishedJourney();
        $journey->update(['status' => 'draft']);
        $token = JourneyPreview::issue($journey);
        $url = '/api/public/journeys/'.$journey->slug;
        $this->getJson($url)->assertNotFound();
        $this->getJson($url.'?preview_token='.urlencode($token))->assertOk()
            ->assertJsonPath('data.is_preview', true)->assertJsonPath('data.pricing.bookable', false)
            ->assertJsonPath('data.seo.is_indexable', false)->assertHeader('Cache-Control', 'no-store, private');
        $other = $this->publishedJourney();
        $this->getJson('/api/public/journeys/'.$other->slug.'?preview_token='.urlencode($token))->assertNotFound();
        $this->getJson($url.'?preview_token=forged')->assertNotFound();
        $this->travel(16)->minutes();
        $this->getJson($url.'?preview_token='.urlencode($token))->assertNotFound();
    }
}
