<?php

namespace Tests\Feature\Auth\Admin;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Filament\Resources\BookingResource;
use App\Models\Admin;
use App\Models\Booking;
use Database\Seeders\RolesPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Bookings carry their own permission family rather than riding on content.*:
 * a booking holds a customer's contact details, so it should not open for
 * someone whose job is editing website copy.
 */
class BookingsPermissionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function actingWith(array $permissions): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::Admin,
            'password' => Hash::make('password'),
        ]);

        if ($permissions !== []) {
            $admin->givePermissionTo($permissions);
        }

        $this->actingAs($admin, 'admin');

        return $admin;
    }

    // ─── content.* does not reach bookings ───────────────────────────────────

    public function test_the_full_content_family_grants_no_access_to_bookings(): void
    {
        $this->actingWith([
            'content.view', 'content.create', 'content.update', 'content.delete', 'content.publish',
        ]);

        $this->assertFalse(BookingResource::canViewAny());
    }

    public function test_content_view_gets_403_from_the_bookings_url(): void
    {
        $this->actingWith(['content.view']);

        $this->get(BookingResource::getUrl('index'))->assertForbidden();
    }

    public function test_content_view_gets_403_from_a_single_booking_url(): void
    {
        $booking = Booking::factory()->create();
        $this->actingWith(['content.view']);

        $this->get(BookingResource::getUrl('view', ['record' => $booking]))->assertForbidden();
    }

    // ─── bookings.* ──────────────────────────────────────────────────────────

    public function test_bookings_view_grants_the_list_and_the_direct_url(): void
    {
        $this->actingWith(['bookings.view']);

        $this->assertTrue(BookingResource::canViewAny());
        $this->get(BookingResource::getUrl('index'))->assertOk();
    }

    public function test_bookings_update_controls_editing(): void
    {
        $booking = Booking::factory()->create();

        $this->actingWith(['bookings.view']);
        $this->assertFalse(BookingResource::canEdit($booking));

        $this->actingWith(['bookings.view', 'bookings.update']);
        $this->assertTrue(BookingResource::canEdit($booking));
    }

    public function test_bookings_delete_controls_deletion_including_bulk(): void
    {
        $booking = Booking::factory()->create();

        $this->actingWith(['bookings.view']);
        $this->assertFalse(BookingResource::canDelete($booking));
        $this->assertFalse(BookingResource::canDeleteAny());
        $this->assertFalse(BookingResource::canForceDeleteAny());

        $this->actingWith(['bookings.view', 'bookings.delete']);
        $this->assertTrue(BookingResource::canDelete($booking));
        $this->assertTrue(BookingResource::canDeleteAny());
        $this->assertTrue(BookingResource::canForceDeleteAny());
    }

    public function test_bookings_are_never_created_from_the_dashboard(): void
    {
        $this->actingWith(['bookings.view', 'bookings.update', 'bookings.delete']);

        $this->assertFalse(BookingResource::canCreate());
    }

    public function test_bookings_restore_follows_the_update_permission(): void
    {
        $booking = Booking::factory()->create();
        $booking->delete();

        $this->actingWith(['bookings.view']);
        $this->assertFalse(BookingResource::canRestore($booking));

        $this->actingWith(['bookings.view', 'bookings.update']);
        $this->assertTrue(BookingResource::canRestore($booking));
        $this->assertTrue(BookingResource::canRestoreAny());
    }

    // ─── Deploy window ───────────────────────────────────────────────────────

    /**
     * Between deploying this code and running the permission seeder, the
     * booking permission rows do not exist yet. Spatie's hasPermissionTo()
     * throws PermissionDoesNotExist for an unknown name, which would turn
     * these pages into 500s rather than 403s, so Admin::holdsPermission()
     * answers "no" instead. It fails closed, never open.
     */
    public function test_a_not_yet_seeded_permission_denies_instead_of_throwing(): void
    {
        Permission::where('guard_name', 'admin')
            ->whereIn('name', ['bookings.view'])
            ->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $admin = $this->actingWith([]);

        $this->assertFalse($admin->holdsPermission('bookings.view'));
        $this->assertFalse(BookingResource::canViewAny());

        $this->get(BookingResource::getUrl('index'))->assertForbidden();
    }
}
