<?php

namespace Tests\Feature;

use App\Enums\ContentStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Services\Journeys\JourneyCostPricing;
use App\Services\Journeys\JourneyPublication;
use Database\Seeders\JourneyPricingSettingSeeder;
use Database\Seeders\OfficialJourneySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

class CommercialJourneySeederCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_reference_drafts_use_generic_expenses_and_the_approved_balloon_increment(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');

        $this->seed(OfficialJourneySeeder::class);

        $luxor = Journey::where('slug', 'luxor-day-trip-from-hurghada')->sole();
        $balloon = Journey::where('slug', 'luxor-balloon-tour-from-hurghada')->sole();
        $cairo = Journey::where('slug', 'cairo-day-trip-from-hurghada')->sole();
        $this->assertSame('guide_cost_egp', $luxor->guide_service_item_key);
        $this->assertSame('guide_cost_egp', $balloon->guide_service_item_key);
        $this->assertSame($luxor->private_vehicle_cost_egp, $balloon->private_vehicle_cost_egp);
        $this->assertSame($luxor->passenger_markups, $balloon->passenger_markups);
        $expense = collect($balloon->operating_cost_items)->sole('key', 'balloon_activity');
        $this->assertSame('500.00', $expense['cost_egp']);
        $this->assertSame('per_traveler', $expense['basis']);
        $this->seed(JourneyPricingSettingSeeder::class);
        $pricing = app(JourneyCostPricing::class);
        $this->assertSame('432.00', $pricing->price($balloon, JourneyBookingType::Private, 2)->allAdultRevenueUsd());
        $this->assertSame('652.00', $pricing->price($balloon, JourneyBookingType::Group, 4)->allAdultRevenueUsd());
        $this->assertNull($cairo->private_vehicle_cost_egp);
        foreach ([$luxor, $balloon, $cairo] as $journey) {
            $this->assertSame(ContentStatus::Draft, $journey->status);
            $this->assertNull($journey->published_at);
        }
    }

    public function test_preparation_brings_no_activity_policy_and_leaves_an_approved_one_alone(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');

        $this->seed(OfficialJourneySeeder::class);

        // Nothing the seeder creates arrives with a restricted-activity
        // policy: the toggle is an administrator's decision, and seeded
        // placeholder text would hold a journey back for no commercial
        // reason.
        $publication = app(JourneyPublication::class);
        foreach (Journey::all() as $journey) {
            $this->assertNotTrue($journey->activity_policy['required'] ?? false, $journey->slug);
            $this->assertNotTrue($journey->activity_policy['approved'] ?? false, $journey->slug);
            $this->assertSame([], $publication->commercialBlockers($journey), $journey->slug);
        }

        // An owner who HAS approved a policy keeps it, word for word,
        // however often the reference content is prepared again.
        $cairo = Journey::where('slug', 'cairo-day-trip-from-hurghada')->sole();
        $approved = [
            'required' => true,
            'behavior' => 'mandatory',
            'item_key' => 'permit_cost_per_traveler_egp',
            'approved' => true,
            'eligibility' => 'Approved eligibility wording.',
            'weather' => 'Approved weather wording.',
            'cancellation' => 'Approved cancellation wording.',
            'minimum_age' => 8,
            'unavailable' => false,
        ];
        $cairo->update(['activity_policy' => $approved]);

        $this->seed(OfficialJourneySeeder::class);
        $this->seed(OfficialJourneySeeder::class);

        // Order is a JSON round-trip detail; every value must be the owner's.
        $this->assertEquals($approved, $cairo->fresh()->activity_policy);
    }

    public function test_repeated_preparation_preserves_owner_values_media_states_and_financial_history(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(OfficialJourneySeeder::class);
        $balloon = Journey::where('slug', 'luxor-balloon-tour-from-hurghada')->sole();
        $balloon->update([
            'private_vehicle_cost_egp' => '7777.00',
            'operating_cost_items' => [['key' => 'owner_activity', 'label' => ['en' => 'Owner activity'], 'cost_egp' => '725.00', 'basis' => 'per_traveler', 'enabled' => true, 'applicability' => 'both']],
            'passenger_markups' => [2 => '19.00'],
            'guide_service_item_key' => null,
            'status' => ContentStatus::Published,
        ]);
        $booking = JourneyBooking::factory()->for($balloon)->create();
        $history = $booking->fresh()->getRawOriginal();
        $configuration = $balloon->fresh()->getRawOriginal();
        $media = Media::orderBy('id')->get()->map->getRawOriginal()->all();
        $keys = array_column($balloon->operating_cost_items, 'key');

        $this->seed(OfficialJourneySeeder::class);
        $this->seed(OfficialJourneySeeder::class);

        $this->assertDatabaseCount('journeys', 3);
        $this->assertSame($configuration, $balloon->fresh()->getRawOriginal());
        $this->assertSame($media, Media::orderBy('id')->get()->map->getRawOriginal()->all());
        $this->assertSame($history, $booking->fresh()->getRawOriginal());
        $this->assertSame($keys, array_column($balloon->fresh()->operating_cost_items, 'key'));
    }
}
