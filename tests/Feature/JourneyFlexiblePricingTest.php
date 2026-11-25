<?php

namespace Tests\Feature;

use App\Actions\Journeys\AssignBookingToDeparture;
use App\Actions\Journeys\CreateJourneyBooking;
use App\Actions\Journeys\CreateJourneyDeparture;
use App\Actions\Journeys\UpdateJourneyDeparture;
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
        $journey->update(['expense_components' => [
            $this->option('tickets', '100', 'per_traveler'), $this->option('adult', '200', 'per_adult'),
            $this->option('child', '50', 'per_child'), $this->option('booking', '500', 'per_booking'), $this->option('departure', '1000', 'per_departure'),
        ]]);
        $quote = app(JourneyBookingPricing::class)->quote($journey, now()->addDays(10), 2, [['age' => 7], ['age' => 2]], JourneyBookingType::Group);
        $this->assertSame('26350.00', $quote->operating->totalCostEgp);
        $this->assertSame('164.69', $quote->baseAdultPrice);
        $this->assertSame('411.73', $quote->total);
        $this->assertTrue($quote->isLossMaking());
    }

    public function test_category_counts_preserve_per_child_and_per_adult_operating_costs(): void
    {
        $journey = $this->publishedJourney();
        $journey->update(['expense_components' => [
            $this->option('tickets', '100', 'per_traveler'), $this->option('adult', '200', 'per_adult'),
            $this->option('child', '50', 'per_child'), $this->option('booking', '500', 'per_booking'), $this->option('departure', '1000', 'per_departure'),
        ]]);

        $quote = app(JourneyBookingPricing::class)->quote($journey, now()->addDays(10), 2, [], JourneyBookingType::Group, childrenCount: 1, youngChildrenCount: 1);

        $this->assertSame('26350.00', $quote->operating->totalCostEgp);
        $this->assertSame('164.69', $quote->baseAdultPrice);
        $this->assertSame('411.73', $quote->total);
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
        $second->update(['expense_components' => [$this->option('boat', '100')]]);
        $rows = app(JourneyCatalogue::class)->paginate(sort: 'price-asc');
        $this->assertSame([$first->id, $second->id], $rows->pluck('id')->all());
        $this->assertSame('112.50', app(JourneyCostPricing::class)->lowestAdultPrice($first));
    }

    public function test_invalid_cost_basis_cannot_be_saved(): void
    {
        $journey = $this->publishedJourney();
        $this->expectException(ValidationException::class);
        $journey->update(['expense_components' => [$this->option('bad', '100', 'guessed')]]);
    }

    public function test_unconfigured_activity_remains_a_publication_blocker(): void
    {
        $journey = Journey::factory()->draft()->create(['slug' => 'luxor-balloon-tour-from-hurghada']);
        $this->assertContains(__('journey_setup.balloon_cost'), app(JourneyPublication::class)->blockers($journey));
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
        $journey->update(['expense_components' => [$this->option('balloon', '1000')], 'activity_policy' => [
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
        $available->update(['expense_components' => [$this->option('tickets', '5000')]]);
        $this->assertSame([$available->id, $journey->id], app(JourneyCatalogue::class)->paginate(sort: 'price-asc')->pluck('id')->all());
        $this->assertSame([$available->id, $journey->id], app(JourneyCatalogue::class)->paginate(sort: 'price-desc')->pluck('id')->all());
    }

    public function test_content_editor_cannot_write_expenses_through_a_forged_form_state(): void
    {
        $this->seedPermissions();
        $journey = $this->publishedJourney();
        $editor = $this->adminWith('content.view', 'content.update');
        Livewire::actingAs($editor, 'admin')->test(EditJourney::class, ['record' => $journey->id])
            ->fillForm(['expense_components' => [$this->option('forged', '100')], 'option_required' => true])
            ->call('save')->assertHasNoFormErrors();
        $this->assertNull($journey->fresh()->expense_components);
        $this->assertFalse($journey->fresh()->option_required);
    }

    public function test_forward_only_pricing_migration_refuses_to_drop_configuration(): void
    {
        $migration = require database_path('migrations/2026_11_25_065303_add_flexible_pricing_to_journeys_table.php');
        try {
            $migration->down();
            $this->fail('Rollback must retain configured expenses.');
        } catch (\RuntimeException) {
            $this->assertTrue(Schema::hasColumns('journeys', ['expense_components', 'booking_options', 'activity_policy']));
        }
    }

    public function test_merged_departure_counts_departure_expenses_once_and_booking_expenses_for_each_booking(): void
    {
        $this->seedPermissions();
        $journey = $this->publishedJourney();
        $journey->update(['expense_components' => [$this->option('boat', '1000', 'per_departure'), $this->option('booking_fee', '500', 'per_booking')]]);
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
        $this->assertSame('760.00', $economics->estimatedCostUsd);
        app(UpdateJourneyDeparture::class)->recordActualCosts($this->journeyAdmin(), $departure, vehicleCost: '9000', guideCost: '3000', permitCost: '20000', mealCost: '4000', extraCost: '2000', egpPerUsd: '50.0000');
        $this->assertSame('38000.00', $departure->fresh()->actualCostEgp());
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
