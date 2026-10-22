<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Removes everything the legacy "Book a Call" / "حجز مكالمة" sales-call
 * scheduling feature owned, whose code was removed in the same change:
 * the `bookings` table, the five `booking_*` availability settings, the
 * `bookings.*` permission family with its stored assignments, and the
 * Booking Call Website Content page with its sections, items and media rows.
 *
 * Not to be confused with "How Booking Works" (`how-booking-works`), a
 * separate theVtravel page that is kept in full — nothing below touches its
 * page, sections, items, media or settings.
 *
 * DESTRUCTIVE AND IRREVERSIBLE. Dropping the table deletes every booking in
 * it, and the deletes below remove rows outright — down() cannot bring any of
 * it back and deliberately does not pretend to. Recovery is only possible
 * from a database backup taken before this migration ran.
 *
 * Shared tables are kept: `settings`, `pages`, `page_sections`,
 * `page_section_items`, `permissions`, `media`, `activity_log` and `admins`
 * all survive, and every statement here is scoped to the rows the feature
 * owned. Deletion inside the CMS runs child-before-parent — media, then
 * section items, then sections, then the page — because page_sections.page_id
 * is ON DELETE RESTRICT.
 *
 * `bookings` is dropped last and is only ever the referencing side: its one
 * remaining foreign key points OUT at `admins` (confirmed_by_admin_id), so no
 * retained table references it and foreign-key checks are never disabled.
 *
 * Media rows attached to the removed page go with it; the files behind them
 * stay on disk and need a separate storage sweep per environment.
 *
 * Every step is a no-op once applied, so this is safe to run on a database
 * where none of it was ever created — a fresh database built from the
 * remaining migrations, for instance.
 */
return new class extends Migration
{
    /** The Website Content page key of the legacy Book a Call page. */
    private const REMOVED_PAGE_KEY = 'booking-call';

    /**
     * The call-availability settings that drove the removed public
     * `/booking/availability` endpoint and the Site Settings "Booking Call"
     * tab. The tab itself disappears with its last row, since that page
     * builds its tabs from the groups present in `settings`.
     *
     * @var list<string>
     */
    private const REMOVED_SETTING_KEYS = [
        'booking_working_days',
        'booking_start_time',
        'booking_end_time',
        'booking_slot_interval_minutes',
        'booking_meeting_duration_minutes',
    ];

    /**
     * The permission family that guarded the removed Bookings dashboard
     * resource, no longer in RolesPermissionsSeeder. There was never a
     * `bookings.create`.
     *
     * @var list<string>
     */
    private const REMOVED_PERMISSIONS = [
        'bookings.view',
        'bookings.update',
        'bookings.delete',
    ];

    /** The morph-map alias the removed Booking model was registered under. */
    private const REMOVED_MORPH_ALIAS = 'booking';

    public function up(): void
    {
        $this->forgetBookingCallPage();
        $this->forgetAvailabilitySettings();
        $this->forgetBookingPermissions();
        $this->forgetBookingMorphRows();

        Schema::dropIfExists('bookings');
    }

    /**
     * This migration destroys data; it cannot be undone. Recreating an empty
     * table and empty rows here would report success while the records stayed
     * gone, and would mask the fact that restoring the pre-migration backup is
     * the only real recovery path.
     */
    public function down(): void
    {
        throw new RuntimeException(
            'remove_legacy_call_booking_feature cannot be rolled back: it permanently deleted the '
            .'bookings table and its records, the booking_* availability settings, the bookings.* '
            .'permissions with their role and admin assignments, and the Booking Call Website '
            .'Content page with its sections and items. Restore the database backup taken before '
            .'this migration instead.'
        );
    }

    /**
     * The Booking Call page, its sections and its section items. The page is
     * no longer declared in WebsiteContentDefinitions, so these rows are
     * unreachable editorial copy for a page that no longer exists: invisible
     * to Website Content and 404 from the public page endpoint.
     *
     * Matched by `key`, so no other page's content is in scope — including
     * `how-booking-works`, which is a different row and is kept.
     */
    private function forgetBookingCallPage(): void
    {
        if (! Schema::hasTable('pages') || ! Schema::hasTable('page_sections')) {
            return;
        }

        $pageIds = DB::table('pages')->where('key', self::REMOVED_PAGE_KEY)->pluck('id');

        if ($pageIds->isEmpty()) {
            return;
        }

        $sectionIds = DB::table('page_sections')->whereIn('page_id', $pageIds)->pluck('id');

        $itemIds = $sectionIds->isEmpty() || ! Schema::hasTable('page_section_items')
            ? collect()
            : DB::table('page_section_items')->whereIn('page_section_id', $sectionIds)->pluck('id');

        $this->forgetMediaFor('page_section_item', $itemIds);
        $this->forgetMediaFor('page_section', $sectionIds);
        $this->forgetMediaFor('page', $pageIds);

        $this->forgetActivityFor('page_section_item', $itemIds);
        $this->forgetActivityFor('page_section', $sectionIds);
        $this->forgetActivityFor('page', $pageIds);

        if ($itemIds->isNotEmpty()) {
            DB::table('page_section_items')->whereIn('id', $itemIds)->delete();
        }

        if ($sectionIds->isNotEmpty()) {
            DB::table('page_sections')->whereIn('id', $sectionIds)->delete();
        }

        DB::table('pages')->whereIn('id', $pageIds)->delete();
    }

    private function forgetAvailabilitySettings(): void
    {
        if (Schema::hasTable('settings')) {
            DB::table('settings')->whereIn('key', self::REMOVED_SETTING_KEYS)->delete();
        }
    }

    /**
     * The permissions themselves plus every stored assignment of them — to a
     * role and to an individual admin — so no role keeps a dangling grant.
     * Every other permission is untouched.
     */
    private function forgetBookingPermissions(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $permissionIds = DB::table('permissions')
            ->where('guard_name', 'admin')
            ->whereIn('name', self::REMOVED_PERMISSIONS)
            ->pluck('id');

        if ($permissionIds->isEmpty()) {
            return;
        }

        foreach (['role_has_permissions', 'model_has_permissions'] as $pivot) {
            if (Schema::hasTable($pivot)) {
                DB::table($pivot)->whereIn('permission_id', $permissionIds)->delete();
            }
        }

        DB::table('permissions')->whereIn('id', $permissionIds)->delete();
    }

    /**
     * Rows in the shared polymorphic tables whose subject was a Booking,
     * found by the morph alias the model was registered under. Scoped to that
     * alias, so no other model's media or audit trail is touched.
     */
    private function forgetBookingMorphRows(): void
    {
        if (Schema::hasTable('media')) {
            DB::table('media')->where('model_type', self::REMOVED_MORPH_ALIAS)->delete();
        }

        if (Schema::hasTable('activity_log')) {
            DB::table('activity_log')->where('subject_type', self::REMOVED_MORPH_ALIAS)->delete();
        }
    }

    /**
     * `media` is shared and kept: only the rows pointing at the records being
     * deleted go, matched by morph alias and id.
     *
     * @param  Collection<int, int>  $modelIds
     */
    private function forgetMediaFor(string $morphAlias, Collection $modelIds): void
    {
        if ($modelIds->isEmpty() || ! Schema::hasTable('media')) {
            return;
        }

        DB::table('media')
            ->where('model_type', $morphAlias)
            ->whereIn('model_id', $modelIds)
            ->delete();
    }

    /**
     * Same rule for the audit trail: only entries whose subject is gone.
     *
     * @param  Collection<int, int>  $subjectIds
     */
    private function forgetActivityFor(string $morphAlias, Collection $subjectIds): void
    {
        if ($subjectIds->isEmpty() || ! Schema::hasTable('activity_log')) {
            return;
        }

        DB::table('activity_log')
            ->where('subject_type', $morphAlias)
            ->whereIn('subject_id', $subjectIds)
            ->delete();
    }
};
