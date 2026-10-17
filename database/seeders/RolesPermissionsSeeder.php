<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolesPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $permissions = [
            // Admin management
            'admins.view' => ['display_name_ar' => 'عرض الموظفين', 'display_name_en' => 'View Employees'],
            'admins.create' => ['display_name_ar' => 'إضافة موظفين', 'display_name_en' => 'Create Employees'],
            'admins.update' => ['display_name_ar' => 'تعديل الموظفين', 'display_name_en' => 'Update Employees'],
            'admins.delete' => ['display_name_ar' => 'حذف الموظفين', 'display_name_en' => 'Delete Employees'],

            // Role management
            'roles.view' => ['display_name_ar' => 'عرض الأدوار', 'display_name_en' => 'View Roles'],
            'roles.create' => ['display_name_ar' => 'إنشاء الأدوار', 'display_name_en' => 'Create Roles'],
            'roles.update' => ['display_name_ar' => 'تعديل الأدوار', 'display_name_en' => 'Update Roles'],
            'roles.delete' => ['display_name_ar' => 'حذف الأدوار', 'display_name_en' => 'Delete Roles'],

            // CMS content management
            'content.view' => ['display_name_ar' => 'عرض المحتوى', 'display_name_en' => 'View Content'],
            'content.create' => ['display_name_ar' => 'إنشاء المحتوى', 'display_name_en' => 'Create Content'],
            'content.update' => ['display_name_ar' => 'تعديل المحتوى', 'display_name_en' => 'Update Content'],
            'content.delete' => ['display_name_ar' => 'حذف المحتوى', 'display_name_en' => 'Delete Content'],
            'content.publish' => ['display_name_ar' => 'نشر المحتوى', 'display_name_en' => 'Publish Content'],

            // Recruiting. Deliberately OUTSIDE content.* — job postings and the
            // applications filed against them are handled by a different
            // function from website copy, and an application carries an
            // applicant's personal data. Both resources share this one family;
            // see JobPolicy for why they are not split further. There is no
            // jobs.* equivalent of content.publish because a posting's status
            // is an ordinary field on the edit form, not a separate action.
            'jobs.view' => ['display_name_ar' => 'عرض الوظائف', 'display_name_en' => 'View Jobs'],
            'jobs.create' => ['display_name_ar' => 'إضافة الوظائف', 'display_name_en' => 'Create Jobs'],
            'jobs.update' => ['display_name_ar' => 'تعديل الوظائف', 'display_name_en' => 'Update Jobs'],
            'jobs.delete' => ['display_name_ar' => 'حذف الوظائف', 'display_name_en' => 'Delete Jobs'],

            // Call bookings. Also outside content.* — a booking is a customer
            // record, not content. No bookings.create: visitors create
            // bookings through the public endpoint and the dashboard has no
            // create page, so the permission would never be checked.
            'bookings.view' => ['display_name_ar' => 'عرض الحجوزات', 'display_name_en' => 'View Bookings'],
            'bookings.update' => ['display_name_ar' => 'تعديل الحجوزات', 'display_name_en' => 'Update Bookings'],
            'bookings.delete' => ['display_name_ar' => 'حذف الحجوزات', 'display_name_en' => 'Delete Bookings'],

            // Settings management
            'settings.view' => ['display_name_ar' => 'عرض الإعدادات', 'display_name_en' => 'View Settings'],
            'settings.update' => ['display_name_ar' => 'تعديل الإعدادات', 'display_name_en' => 'Update Settings'],

            // Integrations settings (e.g. Google Analytics) — kept separate
            // from settings.* since it's a different audience: engineers
            // wiring up an integration, not general site editors.
            'settings.integrations.view' => ['display_name_ar' => 'عرض إعدادات التكاملات', 'display_name_en' => 'View Integrations Settings'],
            'settings.integrations.update' => ['display_name_ar' => 'تعديل إعدادات التكاملات', 'display_name_en' => 'Update Integrations Settings'],

            // Marketing tracking pixels. Deliberately OUTSIDE the settings.*
            // family: a pixel ID is tracking/analytics configuration with
            // privacy implications, not website content — only the super
            // admin holds it by default.
            'marketing.pixels.view' => ['display_name_ar' => 'عرض إعدادات البيكسل', 'display_name_en' => 'View Pixel Settings'],
            'marketing.pixels.update' => ['display_name_ar' => 'تعديل إعدادات البيكسل', 'display_name_en' => 'Update Pixel Settings'],

            // Reports — read-only traffic/analytics reporting, broader than
            // editing integration credentials.
            'reports.view' => ['display_name_ar' => 'عرض التقارير', 'display_name_en' => 'View Reports'],

            // Contact messages
            'contact_messages.view' => ['display_name_ar' => 'عرض الرسائل', 'display_name_en' => 'View Contact Messages'],
            'contact_messages.update' => ['display_name_ar' => 'تعديل الرسائل', 'display_name_en' => 'Update Contact Messages'],
            'contact_messages.delete' => ['display_name_ar' => 'حذف الرسائل', 'display_name_en' => 'Delete Contact Messages'],
        ];

        foreach ($permissions as $name => $displayNames) {
            $permission = Permission::firstOrCreate(
                ['name' => $name, 'guard_name' => 'admin'],
                $displayNames
            );
            $permission->update($displayNames);
        }

        [$superAdmin] = $this->role(
            'super_admin',
            ['display_name_ar' => 'مدير عام', 'display_name_en' => 'Super Admin'],
        );

        [$admin, $adminIsNew] = $this->role(
            'admin',
            ['display_name_ar' => 'مدير', 'display_name_en' => 'Admin'],
        );

        [$contentManager, $contentManagerIsNew] = $this->role(
            'content_manager',
            ['display_name_ar' => 'مشرف محتوى', 'display_name_en' => 'Content Manager'],
        );

        // Nothing below ever detaches: syncPermissions() is deliberately not
        // used anywhere in this seeder.
        //
        // The super admin role is the one exception to "leave existing roles
        // alone" — it is defined as holding everything, so it is topped up on
        // every run. givePermissionTo() attaches only what is missing, so a
        // permission added to this seeder later reaches the super admin without
        // disturbing anything already granted.
        $superAdmin->givePermissionTo(
            Permission::where('guard_name', 'admin')->get()
        );

        // The two baseline staff roles are seeded ONLY when this run created
        // them. On an existing database their permission sets are left exactly
        // as they are, because by then they are operator-owned: a permission
        // granted through the Permissions page stays granted, and — just as
        // important — one deliberately taken away is not silently handed back.
        if ($adminIsNew) {
            $admin->givePermissionTo([
                'admins.view',
                'admins.create',
                'admins.update',
                'roles.view',
                'content.view',
                'reports.view',
            ]);
        }

        if ($contentManagerIsNew) {
            $contentManager->givePermissionTo([
                'admins.view',
                'roles.view',
                'content.view',
                'content.create',
                'content.update',
                'content.delete',
                'content.publish',
                'settings.view',
                'settings.update',
                'contact_messages.view',
                'contact_messages.update',
            ]);
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /**
     * Finds or creates a role and refreshes its display names, reporting
     * whether this run created it. Only the labels are ever overwritten — the
     * role's permissions are never touched here.
     *
     * @param  array{display_name_ar: string, display_name_en: string}  $displayNames
     * @return array{0: Role, 1: bool}
     */
    private function role(string $name, array $displayNames): array
    {
        $role = Role::firstOrCreate(
            ['name' => $name, 'guard_name' => 'admin'],
            $displayNames
        );

        $wasCreated = $role->wasRecentlyCreated;

        $role->update($displayNames);

        return [$role, $wasCreated];
    }
}
