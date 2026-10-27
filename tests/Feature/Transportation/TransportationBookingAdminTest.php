<?php

namespace Tests\Feature\Transportation;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\Transportation\TransportationBookingStatus;
use App\Filament\Resources\DriverResource;
use App\Filament\Resources\DriverResource\Pages\CreateDriver;
use App\Filament\Resources\DriverResource\Pages\EditDriver;
use App\Filament\Resources\TransportationBookingResource;
use App\Filament\Resources\TransportationBookingResource\Pages\ViewTransportationBooking;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\TransportationBooking;
use App\Models\TransportationSetting;
use Database\Seeders\RolesPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The transportation screens in the admin panel: who may do what, and what
 * each action actually does to the booking.
 *
 * The lifecycle rules themselves are covered by
 * TransportationBookingLifecycleTest — what matters here is that the
 * dashboard reaches those rules rather than bypassing them, and that the
 * permission family really gates each button.
 */
class TransportationBookingAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        // Completion reads the global commission rate and refuses without
        // one; the financial screens have their own tests, so a rate is set
        // here simply so the lifecycle buttons behave as they did.
        TransportationSetting::current()
            ->forceFill(['driver_commission_percentage' => '10.00'])
            ->save();
    }

    /** @param  array<int, string>  $permissions */
    private function actingWith(array $permissions, AdminType $type = AdminType::Admin): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => $type,
        ]);

        if ($permissions !== []) {
            $admin->givePermissionTo($permissions);
        }

        $this->actingAs($admin, 'admin');

        return $admin;
    }

    private function superAdmin(): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::SuperAdmin,
        ]);
        $admin->assignRole('super_admin');

        return $admin;
    }

    private function viewPage(TransportationBooking $booking, ?Admin $admin = null): Testable
    {
        return Livewire::actingAs($admin ?? $this->superAdmin(), 'admin')
            ->test(ViewTransportationBooking::class, ['record' => $booking->getRouteKey()])
            ->assertOk();
    }

    // ── Reading the screens ────────────────────────────────────────────────

    public function test_the_booking_list_and_detail_pages_load(): void
    {
        $booking = TransportationBooking::factory()->create();
        $this->actingWith(['transportation_bookings.view']);

        $this->get(TransportationBookingResource::getUrl('index'))->assertOk();
        $this->get(TransportationBookingResource::getUrl('view', ['record' => $booking]))->assertOk();
    }

    public function test_the_content_family_grants_no_access_to_transportation(): void
    {
        $booking = TransportationBooking::factory()->create();
        $this->actingWith(['content.view', 'content.create', 'content.update', 'content.delete', 'content.publish']);

        $this->assertFalse(TransportationBookingResource::canViewAny());
        $this->assertFalse(DriverResource::canViewAny());
        $this->get(TransportationBookingResource::getUrl('index'))->assertForbidden();
        $this->get(TransportationBookingResource::getUrl('view', ['record' => $booking]))->assertForbidden();
        $this->get(DriverResource::getUrl('index'))->assertForbidden();
    }

    public function test_the_driver_roster_needs_its_own_permission(): void
    {
        $this->actingWith(['transportation_bookings.view']);
        $this->assertFalse(DriverResource::canViewAny());

        $this->actingWith(['drivers.view']);
        $this->assertTrue(DriverResource::canViewAny());
        $this->get(DriverResource::getUrl('index'))->assertOk();
    }

    public function test_a_driver_detail_page_loads_with_its_trip_lists(): void
    {
        $driver = Driver::factory()->create();
        TransportationBooking::factory()->assignedTo($driver)->create();
        $this->actingWith(['drivers.view', 'transportation_bookings.view']);

        $this->get(DriverResource::getUrl('view', ['record' => $driver]))->assertOk();
    }

    public function test_the_detail_page_shows_the_customer_and_trip_details(): void
    {
        $booking = TransportationBooking::factory()->create([
            'customer_full_name' => 'Yusuf Kamal',
            'pickup_location' => 'Sharm El Sheikh Airport',
        ]);

        $this->viewPage($booking)
            ->assertSee('Yusuf Kamal')
            ->assertSee('Sharm El Sheikh Airport')
            ->assertSee($booking->reference);
    }

    // ── Action authorization ───────────────────────────────────────────────

    public function test_each_lifecycle_action_is_hidden_without_its_own_permission(): void
    {
        $viewer = $this->actingWith(['transportation_bookings.view']);
        $booking = TransportationBooking::factory()->create();

        $this->viewPage($booking, $viewer)
            ->assertActionHidden('review')
            ->assertActionHidden('confirm')
            ->assertActionHidden('assignDriver')
            ->assertActionHidden('cancel')
            ->assertActionHidden('editNotes');
    }

    public function test_review_needs_the_review_permission(): void
    {
        $admin = $this->actingWith(['transportation_bookings.view', 'transportation_bookings.review']);
        $booking = TransportationBooking::factory()->create();

        $this->viewPage($booking, $admin)
            ->assertActionVisible('review')
            ->assertActionHidden('confirm')
            ->callAction('review');

        $this->assertSame(TransportationBookingStatus::InReview, $booking->fresh()->status);
    }

    public function test_the_review_permission_alone_cannot_confirm(): void
    {
        $admin = $this->actingWith(['transportation_bookings.view', 'transportation_bookings.review']);
        $booking = TransportationBooking::factory()->create();

        $this->assertFalse($admin->can('confirm', $booking));
        $this->assertFalse($admin->can('complete', $booking));
        $this->assertFalse($admin->can('cancel', $booking));
        $this->assertFalse($admin->can('assignDriver', $booking));
    }

    // ── Actions through the dashboard ──────────────────────────────────────

    public function test_confirming_through_the_dashboard_records_the_price_and_the_time(): void
    {
        $admin = $this->actingWith(['transportation_bookings.view', 'transportation_bookings.confirm']);
        $booking = TransportationBooking::factory()->inReview()->create();
        $agreedPickup = $booking->pickup_at->copy()->addHours(2);

        $this->viewPage($booking, $admin)
            ->callAction('confirm', [
                'price_usd' => 88.00,
                'pickup_at' => $agreedPickup->toDateTimeString(),
            ])
            ->assertHasNoActionErrors();

        $booking->refresh();

        $this->assertSame(TransportationBookingStatus::Confirmed, $booking->status);
        $this->assertSame('88.00', $booking->confirmed_price_usd);
        $this->assertSame($agreedPickup->format('Y-m-d H:i'), $booking->pickup_at->format('Y-m-d H:i'));
    }

    public function test_confirming_without_a_price_fails_validation(): void
    {
        $admin = $this->actingWith(['transportation_bookings.view', 'transportation_bookings.confirm']);
        $booking = TransportationBooking::factory()->create();

        $this->viewPage($booking, $admin)
            ->callAction('confirm', [
                'price_usd' => null,
                'pickup_at' => $booking->pickup_at->toDateTimeString(),
            ])
            ->assertHasActionErrors(['price_usd']);

        $this->assertSame(TransportationBookingStatus::Pending, $booking->fresh()->status);
    }

    public function test_assigning_a_driver_through_the_dashboard_records_the_history(): void
    {
        $admin = $this->actingWith(['transportation_bookings.view', 'transportation_bookings.assign_driver']);
        $booking = TransportationBooking::factory()->confirmed()->create();
        $driver = Driver::factory()->create();

        $this->viewPage($booking, $admin)
            ->callAction('assignDriver', ['driver_id' => $driver->getKey()])
            ->assertHasNoActionErrors();

        $booking->refresh();

        $this->assertSame($driver->getKey(), $booking->driver_id);
        $this->assertCount(1, $booking->assignments);
        $this->assertSame($admin->getKey(), $booking->assignments->first()->assigned_by_admin_id);
    }

    public function test_cancelling_through_the_dashboard_requires_a_reason(): void
    {
        $admin = $this->actingWith(['transportation_bookings.view', 'transportation_bookings.cancel']);
        $booking = TransportationBooking::factory()->confirmed()->create();

        $this->viewPage($booking, $admin)
            ->callAction('cancel', ['cancellation_reason' => null])
            ->assertHasActionErrors(['cancellation_reason']);

        $this->assertSame(TransportationBookingStatus::Confirmed, $booking->fresh()->status);

        $this->viewPage($booking->fresh(), $admin)
            ->callAction('cancel', ['cancellation_reason' => 'Guest no longer travelling.'])
            ->assertHasNoActionErrors();

        $this->assertSame(TransportationBookingStatus::Cancelled, $booking->fresh()->status);
    }

    public function test_completing_through_the_dashboard_freezes_the_driver(): void
    {
        $admin = $this->actingWith(['transportation_bookings.view', 'transportation_bookings.complete']);
        $driver = Driver::factory()->create();
        $booking = TransportationBooking::factory()->confirmed()->assignedTo($driver)->create();

        $this->viewPage($booking, $admin)->callAction('complete');

        $this->assertSame(TransportationBookingStatus::Completed, $booking->fresh()->status);
        $this->assertSame($driver->getKey(), $booking->fresh()->completed_driver_id);
    }

    public function test_completing_an_unassigned_booking_leaves_it_confirmed(): void
    {
        $admin = $this->actingWith(['transportation_bookings.view', 'transportation_bookings.complete']);
        $booking = TransportationBooking::factory()->confirmed()->create();

        // The button is offered (the booking is confirmed) but the domain
        // action refuses, and the refusal surfaces as a notification rather
        // than a half-applied state change.
        $this->viewPage($booking, $admin)->callAction('complete');

        $this->assertSame(TransportationBookingStatus::Confirmed, $booking->fresh()->status);
        $this->assertNull($booking->fresh()->completed_at);
    }

    public function test_notes_can_be_edited_with_the_update_permission(): void
    {
        $admin = $this->actingWith(['transportation_bookings.view', 'transportation_bookings.update']);
        $booking = TransportationBooking::factory()->create();

        $this->viewPage($booking, $admin)
            ->callAction('editNotes', ['admin_notes' => 'Guest prefers a quiet driver.'])
            ->assertHasNoActionErrors();

        $this->assertSame('Guest prefers a quiet driver.', $booking->fresh()->admin_notes);
    }

    // ── Completed and cancelled bookings are read-only ────────────────────

    public function test_a_completed_booking_offers_no_operational_action(): void
    {
        $driver = Driver::factory()->create();
        $booking = TransportationBooking::factory()->completed($driver)->create();

        $this->viewPage($booking)
            ->assertActionHidden('review')
            ->assertActionHidden('confirm')
            ->assertActionHidden('assignDriver')
            ->assertActionHidden('complete')
            ->assertActionHidden('cancel');
    }

    public function test_a_cancelled_booking_offers_no_operational_action(): void
    {
        $booking = TransportationBooking::factory()->cancelled()->create();

        $this->viewPage($booking)
            ->assertActionHidden('review')
            ->assertActionHidden('confirm')
            ->assertActionHidden('assignDriver')
            ->assertActionHidden('complete')
            ->assertActionHidden('cancel');
    }

    public function test_notes_stay_editable_on_a_settled_booking(): void
    {
        $booking = TransportationBooking::factory()->completed()->create();

        $this->viewPage($booking)->assertActionVisible('editNotes');
    }

    public function test_there_is_no_create_page_for_bookings(): void
    {
        $this->superAdmin();

        $this->assertArrayNotHasKey('create', TransportationBookingResource::getPages());
        $this->assertArrayNotHasKey('edit', TransportationBookingResource::getPages());
        $this->assertFalse($this->superAdmin()->can('create', TransportationBooking::class));
    }

    // ── Managing the roster through Filament ─────────────────────────────

    public function test_a_driver_can_be_created_through_filament_with_their_one_vehicle(): void
    {
        $admin = $this->actingWith(['drivers.view', 'drivers.create']);

        Livewire::actingAs($admin, 'admin')
            ->test(CreateDriver::class)
            ->fillForm([
                'name' => 'Mahmoud Saleh',
                'phone_number' => '+201001112223',
                'whatsapp_number' => '+201001112223',
                'car_type' => 'Minivan',
                'car_make_model' => 'Toyota Hiace',
                'license_plate' => 'ABC-1234',
                'passenger_capacity' => 7,
                'luggage_capacity' => 6,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $driver = Driver::sole();

        $this->assertSame('Mahmoud Saleh', $driver->name);
        $this->assertSame(7, $driver->passenger_capacity);
        $this->assertSame('ABC-1234', $driver->license_plate);
        $this->assertSame($admin->getKey(), $driver->created_by_admin_id);
    }

    public function test_creating_a_driver_needs_the_create_permission(): void
    {
        $this->actingWith(['drivers.view']);

        $this->assertFalse(DriverResource::canCreate());
        $this->get(DriverResource::getUrl('create'))->assertForbidden();
    }

    public function test_a_driver_can_be_deactivated_through_filament(): void
    {
        $admin = $this->actingWith(['drivers.view', 'drivers.update']);
        $driver = Driver::factory()->create();

        Livewire::actingAs($admin, 'admin')
            ->test(EditDriver::class, ['record' => $driver->getRouteKey()])
            ->fillForm(['is_active' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse($driver->fresh()->is_active);
        $this->assertSame($admin->getKey(), $driver->fresh()->updated_by_admin_id);
    }

    // ── The WhatsApp contact action ───────────────────────────────────────

    public function test_the_whatsapp_action_points_at_the_normalized_number(): void
    {
        $booking = TransportationBooking::factory()->create([
            'customer_phone_e164' => '+201112223334',
        ]);

        $this->viewPage($booking)->assertActionHasUrl('whatsapp', 'https://wa.me/201112223334');
    }
}
