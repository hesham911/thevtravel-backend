<?php

namespace App\Support\Notifications;

use App\Enums\AdminType;
use App\Models\Admin;

/**
 * Who receives the internal "New Booking Received" notice.
 *
 * Single source of truth for the resolution order, so no caller has to know
 * about the config key or how a Super Admin is identified:
 *
 *  1. `notifications.booking_email` (BOOKING_NOTIFICATION_EMAIL) — lets the
 *     company route the notice to a shared mailbox without touching an admin
 *     account.
 *  2. The Super Admin account's own email address.
 *
 * No address is ever hardcoded: when neither resolves, this returns null and
 * the caller sends nothing (see BookingController::notifyCompanyOfNewBooking).
 *
 * The Super Admin is identified the same way the rest of the application
 * identifies it — AdminType::SuperAdmin on the admins table, the type the
 * Access Management page protects (see AccessManagementPage) — not by
 * comparing against SUPER_ADMIN_EMAIL, which is only a seed-time default.
 * There is exactly one such account by design; the ordering below just makes
 * the answer deterministic if that ever stops being true. Soft-deleted
 * accounts are excluded by the model's global scope, and status is
 * deliberately not filtered: this is the company's address, and a suspended
 * account should not silently leave new bookings unannounced.
 */
class BookingNotificationRecipient
{
    public const CONFIG_KEY = 'notifications.booking_email';

    public const ENV_KEY = 'BOOKING_NOTIFICATION_EMAIL';

    public static function resolve(): ?string
    {
        return self::configured() ?? self::superAdminEmail();
    }

    private static function configured(): ?string
    {
        $configured = config(self::CONFIG_KEY);

        if (! is_string($configured)) {
            return null;
        }

        $configured = trim($configured);

        return $configured === '' ? null : $configured;
    }

    private static function superAdminEmail(): ?string
    {
        $email = Admin::query()
            ->where('type', AdminType::SuperAdmin)
            ->orderBy('id')
            ->value('email');

        if (! is_string($email)) {
            return null;
        }

        $email = trim($email);

        return $email === '' ? null : $email;
    }
}
