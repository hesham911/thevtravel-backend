<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Journey;
use App\Models\JourneyPricingSetting;
use App\Models\Setting;
use App\Support\Content\ApprovedContentBaseline;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\JourneyPricingSettingSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FreshInstallationSeederTest extends TestCase
{
    use RefreshDatabase;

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
        foreach ([
            'permit_cost_per_traveler_egp' => '2500.00',
            'meal_cost_per_traveler_egp' => '500.00',
            'private_vehicle_cost_egp' => '6000.00',
            'microbus_cost_egp' => '9000.00',
            'guide_cost_egp' => '3000.00',
            'private_markup_percentage' => '35.00',
            'group_markup_percentage' => '25.00',
        ] as $column => $value) {
            $this->assertSame($value, $luxor->{$column});
        }
        $this->assertNull($luxor->minibus_cost_egp);
        $this->assertSame('50.0000', JourneyPricingSetting::current()->egp_per_usd);
        $this->assertDatabaseCount('admins', 0);
        $this->assertDatabaseCount('journey_bookings', 0);
        $luxor->update(['guide_cost_egp' => '3100.00']);
        JourneyPricingSetting::current()->update(['egp_per_usd' => '48.0000']);
        Setting::where('key', 'site_name')->update(['value' => 'Owner accepted name']);

        $this->seed(DatabaseSeeder::class);

        $this->assertSame('3100.00', $luxor->fresh()->guide_cost_egp);
        $this->assertSame('48.0000', JourneyPricingSetting::current()->egp_per_usd);
        $this->assertSame('Owner accepted name', Setting::where('key', 'site_name')->value('value'));
        $this->assertDatabaseCount('journeys', 3);
        $this->assertDatabaseCount('journey_bookings', 0);
    }

    public function test_reseed_preserves_an_exchange_rate_explicitly_cleared_by_an_admin(): void
    {
        $admin = Admin::factory()->create();
        JourneyPricingSetting::current()->update(['egp_per_usd' => null, 'updated_by_admin_id' => $admin->id]);

        $this->seed(JourneyPricingSettingSeeder::class);

        $this->assertNull(JourneyPricingSetting::current()->egp_per_usd);
    }
}
