<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Drops the tables left behind by the Services, Service Categories,
 * Projects, Careers (Job Postings), Job Applications and Team Members
 * modules, whose code was removed in the same change, and clears the rows
 * those modules owned inside tables that are kept.
 *
 * DESTRUCTIVE AND IRREVERSIBLE. Dropping a table deletes every record in it,
 * and the deletes below remove rows outright — down() cannot bring any of it
 * back and deliberately does not pretend to. Recovery is only possible from a
 * database backup taken before this migration ran.
 *
 * Order matters: a child table goes before the parent it points at
 * (services → service_categories, job_applications → job_postings) so the
 * foreign keys resolve naturally. Foreign-key checks are never disabled, and
 * nothing cascades into a retained table: every removed table's remaining
 * foreign keys point OUT at `admins` (created_by/updated_by/reviewed_by),
 * so `admins` is only ever the referenced side and is untouched.
 *
 * Each step is a no-op when it has already been applied, so the migration is
 * safe on a database where these tables never existed — a fresh database
 * built from the remaining migrations, for instance.
 */
return new class extends Migration
{
    /**
     * Child-before-parent. Verified against the live schema: the only
     * foreign keys referencing any of these tables come from within the list
     * itself (services.service_category_id, job_applications.job_posting_id).
     *
     * @var list<string>
     */
    private const DROP_IN_ORDER = [
        'services',
        'service_categories',
        'job_applications',
        'job_postings',
        'projects',
        'team_members',
    ];

    /**
     * Morph-map aliases the removed models were registered under, used to
     * find their rows in the polymorphic tables that are kept.
     *
     * @var list<string>
     */
    private const REMOVED_MORPH_ALIASES = [
        'service',
        'service_category',
        'project',
        'team_member',
        'job_posting',
        'job_application',
    ];

    public function up(): void
    {
        $this->forgetMediaRecords();
        $this->forgetActivityLog();
        $this->forgetRecruitingPermissions();

        foreach (self::DROP_IN_ORDER as $table) {
            Schema::dropIfExists($table);
        }
    }

    /**
     * This migration destroys data; it cannot be undone. Recreating empty
     * tables here would be worse than doing nothing — it would report success
     * while the records stayed gone and would mask the fact that the only
     * real recovery path is restoring the pre-migration backup.
     */
    public function down(): void
    {
        throw new RuntimeException(
            'drop_legacy_module_tables cannot be rolled back: it permanently deleted the '
            .'Services, Service Categories, Projects, Job Postings, Job Applications and '
            .'Team Members tables and their records. Restore the database backup taken '
            .'before this migration instead.'
        );
    }

    /**
     * `media` is a shared table that is kept. Only the rows attached to the
     * removed models go, by their morph-map alias — every other model's media
     * is left exactly as it is. The files on disk are deliberately NOT
     * touched here; they are orphaned until a separate storage sweep.
     */
    private function forgetMediaRecords(): void
    {
        if (Schema::hasTable('media')) {
            DB::table('media')->whereIn('model_type', self::REMOVED_MORPH_ALIASES)->delete();
        }
    }

    /** Same rule for the audit trail: only entries whose subject is gone. */
    private function forgetActivityLog(): void
    {
        if (Schema::hasTable('activity_log')) {
            DB::table('activity_log')->whereIn('subject_type', self::REMOVED_MORPH_ALIASES)->delete();
        }
    }

    /**
     * The jobs.* family guarded Job Postings and Job Applications only, and
     * no longer appears in RolesPermissionsSeeder. Its role and model
     * assignments go with it; every other permission is untouched.
     */
    private function forgetRecruitingPermissions(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $permissionIds = DB::table('permissions')
            ->where('guard_name', 'admin')
            ->whereIn('name', ['jobs.view', 'jobs.create', 'jobs.update', 'jobs.delete'])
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
};
