<?php

namespace Tests\Feature\Auth\Admin;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Filament\Resources\BookingResource;
use App\Filament\Resources\JobApplicationResource;
use App\Filament\Resources\JobPostingResource;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\JobApplication;
use App\Models\JobPosting;
use Database\Seeders\RolesPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Jobs and Bookings carry their own permission families rather than riding on
 * content.*.
 *
 * Job applications hold an applicant's personal data and a booking holds a
 * customer's contact details, so neither should open for someone whose job is
 * editing website copy. Job postings and job applications deliberately share
 * one jobs.* family — an application only exists against a posting and the same
 * recruiting function handles both.
 */
class JobsAndBookingsPermissionsTest extends TestCase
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

    // ─── content.* no longer reaches either area ─────────────────────────────

    public function test_the_full_content_family_grants_no_access_to_jobs(): void
    {
        $this->actingWith([
            'content.view', 'content.create', 'content.update', 'content.delete', 'content.publish',
        ]);

        $this->assertFalse(JobPostingResource::canViewAny());
        $this->assertFalse(JobApplicationResource::canViewAny());
    }

    public function test_the_full_content_family_grants_no_access_to_bookings(): void
    {
        $this->actingWith([
            'content.view', 'content.create', 'content.update', 'content.delete', 'content.publish',
        ]);

        $this->assertFalse(BookingResource::canViewAny());
    }

    public function test_content_view_gets_403_from_the_job_postings_url(): void
    {
        $this->actingWith(['content.view']);

        $this->get(JobPostingResource::getUrl('index'))->assertForbidden();
    }

    public function test_content_view_gets_403_from_the_job_applications_url(): void
    {
        $this->actingWith(['content.view']);

        $this->get(JobApplicationResource::getUrl('index'))->assertForbidden();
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

    public function test_content_view_gets_403_from_a_single_job_application_url(): void
    {
        $application = JobApplication::factory()->create();
        $this->actingWith(['content.view']);

        $this->get(JobApplicationResource::getUrl('view', ['record' => $application]))->assertForbidden();
    }

    // ─── jobs.* ──────────────────────────────────────────────────────────────

    public function test_jobs_view_grants_both_job_lists(): void
    {
        $this->actingWith(['jobs.view']);

        $this->assertTrue(JobPostingResource::canViewAny());
        $this->assertTrue(JobApplicationResource::canViewAny());
    }

    public function test_jobs_view_opens_the_job_urls_directly(): void
    {
        $this->actingWith(['jobs.view']);

        $this->get(JobPostingResource::getUrl('index'))->assertOk();
        $this->get(JobApplicationResource::getUrl('index'))->assertOk();
    }

    public function test_jobs_create_controls_job_posting_creation(): void
    {
        $this->actingWith(['jobs.view']);
        $this->assertFalse(JobPostingResource::canCreate());

        $this->actingWith(['jobs.view', 'jobs.create']);
        $this->assertTrue(JobPostingResource::canCreate());
    }

    public function test_job_applications_can_never_be_created_from_the_dashboard(): void
    {
        $this->actingWith(['jobs.view', 'jobs.create', 'jobs.update', 'jobs.delete']);

        $this->assertFalse(JobApplicationResource::canCreate());
    }

    public function test_jobs_update_controls_editing(): void
    {
        $posting = JobPosting::factory()->create();
        $application = JobApplication::factory()->create();

        $this->actingWith(['jobs.view']);
        $this->assertFalse(JobPostingResource::canEdit($posting));
        $this->assertFalse(JobApplicationResource::canEdit($application));

        $this->actingWith(['jobs.view', 'jobs.update']);
        $this->assertTrue(JobPostingResource::canEdit($posting));
        $this->assertTrue(JobApplicationResource::canEdit($application));
    }

    public function test_jobs_delete_controls_deletion_including_bulk(): void
    {
        $posting = JobPosting::factory()->create();

        $this->actingWith(['jobs.view']);
        $this->assertFalse(JobPostingResource::canDelete($posting));
        $this->assertFalse(JobPostingResource::canDeleteAny());
        $this->assertFalse(JobPostingResource::canForceDeleteAny());

        $this->actingWith(['jobs.view', 'jobs.delete']);
        $this->assertTrue(JobPostingResource::canDelete($posting));
        $this->assertTrue(JobPostingResource::canDeleteAny());
        $this->assertTrue(JobPostingResource::canForceDeleteAny());
    }

    public function test_jobs_create_alone_does_not_grant_the_list(): void
    {
        $this->actingWith(['jobs.create']);

        $this->assertFalse(JobPostingResource::canViewAny());
        $this->get(JobPostingResource::getUrl('index'))->assertForbidden();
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

    // ─── the two families stay independent ───────────────────────────────────

    public function test_jobs_view_does_not_leak_into_bookings_or_content(): void
    {
        $this->actingWith(['jobs.view']);

        $this->assertFalse(BookingResource::canViewAny());
        $this->get(BookingResource::getUrl('index'))->assertForbidden();
    }

    public function test_bookings_view_does_not_leak_into_jobs_or_content(): void
    {
        $this->actingWith(['bookings.view']);

        $this->assertFalse(JobPostingResource::canViewAny());
        $this->get(JobPostingResource::getUrl('index'))->assertForbidden();
    }

    // ─── Deploy window ───────────────────────────────────────────────────────

    /**
     * Between deploying this code and running the permission seeder, the new
     * recruiting and booking permission rows do not exist yet. Spatie's
     * hasPermissionTo() throws PermissionDoesNotExist for an unknown name,
     * which would turn these pages into 500s rather than 403s, so
     * Admin::holdsPermission() answers "no" instead. It fails closed, never
     * open.
     */
    public function test_a_not_yet_seeded_permission_denies_instead_of_throwing(): void
    {
        Permission::where('guard_name', 'admin')
            ->whereIn('name', ['jobs.view', 'bookings.view'])
            ->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $admin = $this->actingWith([]);

        $this->assertFalse($admin->holdsPermission('jobs.view'));
        $this->assertFalse(JobPostingResource::canViewAny());
        $this->assertFalse(BookingResource::canViewAny());

        $this->get(JobPostingResource::getUrl('index'))->assertForbidden();
        $this->get(BookingResource::getUrl('index'))->assertForbidden();
    }
}
