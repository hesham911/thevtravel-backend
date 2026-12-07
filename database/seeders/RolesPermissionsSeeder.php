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

            // Drivers. Their own family rather than content.*: a driver row
            // holds a person's phone number and a licence plate, which is
            // operational data and not website copy.
            'drivers.view' => ['display_name_ar' => 'عرض السائقين', 'display_name_en' => 'View Drivers'],
            'drivers.create' => ['display_name_ar' => 'إضافة سائقين', 'display_name_en' => 'Create Drivers'],
            'drivers.update' => ['display_name_ar' => 'تعديل السائقين', 'display_name_en' => 'Update Drivers'],
            'drivers.delete' => ['display_name_ar' => 'حذف السائقين', 'display_name_en' => 'Delete Drivers'],

            // Transportation bookings. The lifecycle moves are separate
            // permissions on purpose — agreeing a fare, dispatching a car and
            // writing a trip off are different jobs, and the person who may
            // pick a request up is not necessarily the one who may say what
            // the customer pays.
            'transportation_bookings.view' => ['display_name_ar' => 'عرض حجوزات النقل', 'display_name_en' => 'View Transportation Bookings'],
            'transportation_bookings.update' => ['display_name_ar' => 'تعديل ملاحظات حجوزات النقل', 'display_name_en' => 'Update Transportation Booking Notes'],
            'transportation_bookings.review' => ['display_name_ar' => 'مراجعة حجوزات النقل', 'display_name_en' => 'Review Transportation Bookings'],
            'transportation_bookings.confirm' => ['display_name_ar' => 'تأكيد حجوزات النقل', 'display_name_en' => 'Confirm Transportation Bookings'],
            'transportation_bookings.assign_driver' => ['display_name_ar' => 'تعيين سائق', 'display_name_en' => 'Assign Driver'],
            'transportation_bookings.complete' => ['display_name_ar' => 'إتمام حجوزات النقل', 'display_name_en' => 'Complete Transportation Bookings'],
            'transportation_bookings.cancel' => ['display_name_ar' => 'إلغاء حجوزات النقل', 'display_name_en' => 'Cancel Transportation Bookings'],
            'transportation_bookings.delete' => ['display_name_ar' => 'حذف حجوزات النقل', 'display_name_en' => 'Delete Transportation Bookings'],

            // Transportation financial configuration. Its own family rather
            // than settings.* or transportation_bookings.*: the commission
            // percentage decides what every driver is paid from the moment it
            // changes, so neither a site editor nor a dispatcher should hold
            // it by virtue of their own job.
            'transportation_settings.view' => ['display_name_ar' => 'عرض إعدادات النقل المالية', 'display_name_en' => 'View Transportation Financial Settings'],
            'transportation_settings.update' => ['display_name_ar' => 'تعديل إعدادات النقل المالية', 'display_name_en' => 'Update Transportation Financial Settings'],

            // Customer collections. Recording that cash changed hands is an
            // accounting act, not dispatch work — and refunding is split off
            // again, because correcting a collected fare is a different
            // decision from recording one.
            'transportation_collections.view' => ['display_name_ar' => 'عرض تحصيلات العملاء', 'display_name_en' => 'View Customer Collections'],
            'transportation_collections.create' => ['display_name_ar' => 'تسجيل تحصيل من العميل', 'display_name_en' => 'Record Customer Collection'],
            'transportation_collections.refund' => ['display_name_ar' => 'تسجيل استرداد للعميل', 'display_name_en' => 'Record Customer Refund'],

            // Driver settlements. Reading an account, taking cash in,
            // settling what is owed, reversing a posted entry and locking a
            // financial period are five different responsibilities, and the
            // last two in particular should not follow from the first.
            'driver_settlements.view' => ['display_name_ar' => 'عرض حسابات السائقين', 'display_name_en' => 'View Driver Accounts'],
            'driver_settlements.handover' => ['display_name_ar' => 'تسجيل تسليم نقدية', 'display_name_en' => 'Record Cash Handover'],
            'driver_settlements.settle' => ['display_name_ar' => 'تسوية حسابات السائقين', 'display_name_en' => 'Settle Driver Accounts'],
            'driver_settlements.reverse' => ['display_name_ar' => 'عكس القيود المالية', 'display_name_en' => 'Reverse Financial Entries'],
            'driver_settlements.close' => ['display_name_ar' => 'إغلاق كشف الحساب الشهري', 'display_name_en' => 'Close Monthly Statement'],

            // Tour guides. Their own family for the same reason drivers have
            // one: a guide row holds a person's phone number and the
            // languages they work in, which is operational data.
            'tour_guides.view' => ['display_name_ar' => 'عرض المرشدين', 'display_name_en' => 'View Tour Guides'],
            'tour_guides.create' => ['display_name_ar' => 'إضافة مرشدين', 'display_name_en' => 'Create Tour Guides'],
            'tour_guides.update' => ['display_name_ar' => 'تعديل المرشدين', 'display_name_en' => 'Update Tour Guides'],
            'tour_guides.delete' => ['display_name_ar' => 'حذف المرشدين', 'display_name_en' => 'Delete Tour Guides'],

            // Journey bookings. Split the same way transfers are, plus two
            // of their own: reading the money on a booking is not part of
            // scheduling it, and the photographs are of identifiable
            // customers rather than catalogue material.
            'journey_bookings.view' => ['display_name_ar' => 'عرض حجوزات الرحلات', 'display_name_en' => 'View Journey Bookings'],
            'journey_bookings.create' => ['display_name_ar' => 'إنشاء حجوزات الرحلات', 'display_name_en' => 'Create Journey Bookings'],
            'journey_bookings.update' => ['display_name_ar' => 'تعديل حجوزات الرحلات', 'display_name_en' => 'Update Journey Bookings'],
            'journey_bookings.agree_price' => ['display_name_ar' => 'اعتماد سعر الرحلة', 'display_name_en' => 'Agree Journey Price'],
            'journey_bookings.assign_driver' => ['display_name_ar' => 'تعيين سائق للرحلة', 'display_name_en' => 'Assign Journey Driver'],
            'journey_bookings.assign_guide' => ['display_name_ar' => 'تعيين مرشد للرحلة', 'display_name_en' => 'Assign Tour Guide'],
            'journey_bookings.confirm' => ['display_name_ar' => 'تأكيد حجوزات الرحلات', 'display_name_en' => 'Confirm Journey Bookings'],
            'journey_bookings.complete' => ['display_name_ar' => 'إتمام حجوزات الرحلات', 'display_name_en' => 'Complete Journey Bookings'],
            'journey_bookings.cancel' => ['display_name_ar' => 'إلغاء حجوزات الرحلات', 'display_name_en' => 'Cancel Journey Bookings'],
            'journey_bookings.pay_guide' => ['display_name_ar' => 'تسجيل دفع المرشد', 'display_name_en' => 'Record Tour Guide Payment'],
            // The driver's counterpart of pay_guide. Its own permission
            // because it settles a different obligation to a different
            // person: whoever may release money to a guide does not
            // automatically decide what leaves the account for a driver.
            'journey_bookings.pay_driver' => ['display_name_ar' => 'تسجيل دفع مقابل النقل', 'display_name_en' => 'Record Transportation Payment'],
            'journey_bookings.view_financials' => ['display_name_ar' => 'عرض مالية حجوزات الرحلات', 'display_name_en' => 'View Journey Booking Financials'],
            'journey_bookings.manage_photos' => ['display_name_ar' => 'إدارة صور الحجز', 'display_name_en' => 'Manage Booking Photos'],
            'journey_bookings.delete' => ['display_name_ar' => 'حذف حجوزات الرحلات', 'display_name_en' => 'Delete Journey Bookings'],

            // Journey cash collections, kept apart from the booking's own
            // lifecycle for the same reason transfers are: recording that
            // cash changed hands is an accounting act.
            'journey_finance.view' => ['display_name_ar' => 'عرض مالية الرحلات', 'display_name_en' => 'View Journey Finance'],
            'journey_finance.record_collection' => ['display_name_ar' => 'تسجيل تحصيل الرحلة', 'display_name_en' => 'Record Journey Collection'],

            // Journey pricing. Its own family rather than content.* or
            // journey_bookings.*: these values decide what every future
            // customer is charged from the moment they change. An editor who
            // may rewrite a journey's itinerary should not be able to change
            // what it sells for, and a booking clerk who may agree one
            // customer's price should not be able to set everyone's.
            'journey_pricing.view' => ['display_name_ar' => 'عرض تسعير الرحلات', 'display_name_en' => 'View Journey Pricing'],
            'journey_pricing.update' => ['display_name_ar' => 'تعديل تسعير الرحلات', 'display_name_en' => 'Update Journey Pricing'],

            // Operational departures — merging Group bookings onto one
            // vehicle. Dispatch work, kept apart from journey_pricing.* so
            // running the vans does not carry the authority to change the
            // margin. Assigning is split from updating because moving a
            // customer between vans is a different responsibility from
            // recording what a van cost.
            'journey_departures.view' => ['display_name_ar' => 'عرض المغادرات التشغيلية', 'display_name_en' => 'View Operational Departures'],
            'journey_departures.create' => ['display_name_ar' => 'إنشاء مغادرات تشغيلية', 'display_name_en' => 'Create Operational Departures'],
            'journey_departures.update' => ['display_name_ar' => 'تعديل المغادرات التشغيلية', 'display_name_en' => 'Update Operational Departures'],
            'journey_departures.assign' => ['display_name_ar' => 'إسناد الحجوزات للمغادرات', 'display_name_en' => 'Assign Bookings to Departures'],
            // Recording what the operation really cost. Separate from
            // update: arranging a van and stating the figures a margin
            // report is built from are different responsibilities.
            'journey_departures.record_expenses' => ['display_name_ar' => 'تسجيل المصروفات الفعلية', 'display_name_en' => 'Record Actual Departure Expenses'],

            // Customer reviews. Publishing is an editorial decision about
            // what the public sees, which is not the same job as running the
            // journey it came from.
            'journey_reviews.view' => ['display_name_ar' => 'عرض تقييمات العملاء', 'display_name_en' => 'View Customer Reviews'],
            'journey_reviews.moderate' => ['display_name_ar' => 'مراجعة ونشر التقييمات', 'display_name_en' => 'Moderate Customer Reviews'],
            'journey_reviews.delete' => ['display_name_ar' => 'حذف التقييمات', 'display_name_en' => 'Delete Customer Reviews'],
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
