<?php

namespace Tests\Feature;

use App\Enums\ContentStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Filament\Resources\JourneyResource\Pages\EditJourney;
use App\Models\Admin;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyPricingSetting;
use App\Models\Setting;
use App\Services\Journeys\JourneyBookingPricing;
use App\Services\Journeys\JourneyCostPricing;
use App\Support\Content\ApprovedContentBaseline;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\JourneyPricingSettingSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

class FreshInstallationSeederTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    /** @return array<string, array{?string, ?string, ?string}> */
    public static function administratorConfigurations(): array
    {
        return [
            'explicit credentials without complexity policy' => ['configured-admin@example.com', 'password', null],
            'absent credentials' => [null, null, 'Set SUPER_ADMIN_EMAIL and SUPER_ADMIN_PASSWORD'],
            'invalid email' => ['invalid-email', 'password', 'invalid SUPER_ADMIN_EMAIL'],
            'unhashable password' => ['configured-admin@example.com', "invalid\0password", 'cannot be hashed'],
        ];
    }

    #[DataProvider('administratorConfigurations')]
    public function test_complete_installation_continues_independently_of_admin_configuration(?string $email, ?string $password, ?string $warning): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');
        config(['auth_features.super_admin.email' => $email, 'auth_features.super_admin.password' => $password]);

        $command = $this->artisan('db:seed', ['--force' => true]);
        if ($warning !== null) {
            $command->expectsOutputToContain($warning);
        }
        $command->assertSuccessful();
        $command->run();

        foreach (ApprovedContentBaseline::PAGES as $key) {
            $this->assertDatabaseHas('pages', ['key' => $key]);
        }
        $this->assertDatabaseCount('journeys', 3);
        $this->assertSame('50.0000', JourneyPricingSetting::current()->egp_per_usd);
        $this->assertDatabaseHas('settings', ['key' => 'site_name']);
        $this->assertDatabaseCount('journey_bookings', 0);
        $this->assertDatabaseCount('users', 0);
        if ($warning !== null) {
            $this->assertDatabaseCount('admins', 0);

            return;
        }

        $this->assertDatabaseCount('admins', 1);
        $this->assertTrue(Auth::guard('admin')->attempt(['email' => $email, 'password' => $password]));
        $admin = Auth::guard('admin')->user();
        $this->assertTrue($admin->canAccessPanel(Filament::getPanel('admin')));
        $this->assertTrue($admin->can('journey_pricing.update'));
        $this->actingAs($admin, 'admin')->get(route('filament.admin.pages.dashboard'))->assertOk();
        $original = $admin->getRawOriginal();
        $permissions = $admin->getAllPermissions()->pluck('name')->sort()->values()->all();
        config(['auth_features.super_admin.password' => null]);

        $this->seed(DatabaseSeeder::class);

        $this->assertSame($original, $admin->fresh()->getRawOriginal());
        $this->assertSame($permissions, $admin->fresh()->getAllPermissions()->pluck('name')->sort()->values()->all());
    }

    public function test_default_seed_initializes_approved_costs_and_preserves_owner_changes(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');
        config(['auth_features.super_admin.email' => null, 'auth_features.super_admin.password' => null]);

        $this->seed(DatabaseSeeder::class);

        $luxor = Journey::where('slug', 'luxor-day-trip-from-hurghada')->firstOrFail();
        $this->assertSame([
            ['permit_cost_per_traveler_egp', '2500.00', 'per_traveler', 'both', true, 'Attraction permits', 'تصاريح المزارات'],
            ['meal_cost_per_traveler_egp', '500.00', 'per_traveler', 'both', true, 'Lunch', 'الغداء'],
            ['guide_cost_egp', '3000.00', 'per_departure', 'both', true, 'Tour guide', 'المرشد السياحي'],
        ], array_map(fn (array $item): array => [$item['key'], $item['cost_egp'], $item['basis'], $item['applicability'], $item['enabled'], $item['label']['en'], $item['label']['ar']], $luxor->operating_cost_items));
        $this->assertSame('6000.00', $luxor->private_vehicle_cost_egp);
        $this->assertSame('9000.00', $luxor->microbus_cost_egp);
        $this->assertSame([1 => '40.00', 2 => '35.00', 3 => '30.00', 4 => '25.00', 5 => '24.00', 6 => '23.00', 7 => '22.00', 8 => '20.00'], $luxor->passenger_markups);
        // The two superseded markup columns: a journey is priced by its
        // per-count markups, and these were never written by the seeder.
        foreach (['private_markup_percentage', 'group_markup_percentage'] as $column) {
            $this->assertNull($luxor->$column);
        }
        foreach (Journey::all() as $journey) {
            $this->assertSame(ContentStatus::Draft, $journey->status);
            if ($journey->slug === 'cairo-day-trip-from-hurghada') {
                $this->assertNull($journey->operating_cost_items);
                $this->assertNull($journey->passenger_markups);
                $this->assertNull($journey->private_vehicle_cost_egp);
                $this->assertNull($journey->microbus_cost_egp);
            }
        }
        $rows = app(JourneyCostPricing::class)->previewTable($luxor);
        $this->assertCount(12, $rows);
        $this->assertSame(['336.00', '406.00', '468.00', '600.00', '670.00', '738.00', '812.00', '864.00'], array_map(fn (array $row): string => $row['price']->baseSellingTotalUsd, array_slice($rows, 0, 8)));
        foreach (array_slice($rows, 8) as $row) {
            $this->assertNull($row['price']);
            $this->assertContains('passenger_markups.'.$row['traveler_count'], $row['missing']);
        }
        $quote = app(JourneyBookingPricing::class)->quote($luxor, now()->addWeek(), 2, bookingType: JourneyBookingType::Private);
        $this->assertSame('406.00', $quote->total);
        $this->assertSame('15000.00', $quote->operating->totalCostEgp);
        $this->assertNull($luxor->minibus_cost_egp);
        $this->assertSame('50.0000', JourneyPricingSetting::current()->egp_per_usd);
        $this->assertDatabaseCount('admins', 0);
        $this->assertDatabaseCount('journey_bookings', 0);
        $mediaBefore = Media::orderBy('id')->get()->map->getRawOriginal()->all();
        $this->assertDatabaseCount('media', 64);
        foreach (Media::all() as $media) {
            $this->assertFileIsReadable($media->getPath());
            foreach ($media->responsiveImages()->files as $file) {
                $this->assertFileIsReadable(Storage::disk($media->disk)->path($media->id.'/responsive-images/'.$file->fileName));
            }
            if ($thumbnail = $media->getCustomProperty('thumbnail_file')) {
                $this->assertFileIsReadable(Storage::disk($media->disk)->path($media->id.'/responsive-images/'.$thumbnail));
            }
        }
        $booking = JourneyBooking::factory()->for($luxor)->create();
        $snapshot = $booking->fresh()->getRawOriginal();
        $items = $luxor->operating_cost_items;
        $items[2]['cost_egp'] = '3100.00';
        $items[2]['label']['en'] = 'Owner guide';
        $markups = $luxor->passenger_markups;
        $markups[2] = '17.00';
        unset($markups[8]);
        $luxor->update(['operating_cost_items' => $items, 'passenger_markups' => $markups, 'private_vehicle_cost_egp' => '6500.00']);
        $ownerConfiguration = $luxor->fresh()->getRawOriginal();
        JourneyPricingSetting::current()->update(['egp_per_usd' => '48.0000']);
        Setting::where('key', 'site_name')->update(['value' => 'Owner accepted name']);

        $this->seed(DatabaseSeeder::class);

        $this->assertSame($ownerConfiguration, $luxor->fresh()->getRawOriginal());
        $this->assertSame($snapshot, $booking->fresh()->getRawOriginal());
        $this->assertSame($mediaBefore, Media::orderBy('id')->get()->map->getRawOriginal()->all());
        $this->assertSame('48.0000', JourneyPricingSetting::current()->egp_per_usd);
        $this->assertSame('Owner accepted name', Setting::where('key', 'site_name')->value('value'));
        $this->assertDatabaseCount('journeys', 3);
        $this->assertDatabaseCount('journey_bookings', 1);
    }

    public function test_reseed_preserves_deliberately_cleared_luxor_pricing(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(DatabaseSeeder::class);
        $luxor = Journey::where('slug', 'luxor-day-trip-from-hurghada')->firstOrFail();
        $luxor->update(['operating_cost_items' => [], 'passenger_markups' => [], 'private_vehicle_cost_egp' => null]);
        $clearedConfiguration = $luxor->fresh()->getRawOriginal();

        $this->seed(DatabaseSeeder::class);

        $this->assertSame($clearedConfiguration, $luxor->fresh()->getRawOriginal());
    }

    public function test_seeded_luxor_pricing_renders_in_filament_without_factory_pricing(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(DatabaseSeeder::class);
        $luxor = Journey::where('slug', 'luxor-day-trip-from-hurghada')->firstOrFail();
        $admin = $this->adminWith('content.view', 'content.update', 'journey_pricing.view', 'journey_pricing.update');

        Livewire::actingAs($admin, 'admin')->test(EditJourney::class, ['record' => $luxor->id])
            ->assertSuccessful()
            ->assertSee('$406.00')
            ->assertSee('$203.00')
            ->assertSee(__('journey_setup.missing_markup'))
            ->assertFormSet(['private_vehicle_cost_egp' => '6000.00', 'microbus_cost_egp' => '9000.00', 'passenger_markups.2' => '35.00']);
    }

    public function test_reseed_preserves_an_exchange_rate_explicitly_cleared_by_an_admin(): void
    {
        $admin = Admin::factory()->create();
        JourneyPricingSetting::current()->update(['egp_per_usd' => null, 'updated_by_admin_id' => $admin->id]);

        $this->seed(JourneyPricingSettingSeeder::class);

        $this->assertNull(JourneyPricingSetting::current()->egp_per_usd);
    }
}
