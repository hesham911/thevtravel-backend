<?php

return [

    /*
     * Where internal, operational notifications about public-site activity are
     * delivered. These are company-facing notices, not visitor mail.
     */

    /*
     * The address that receives the "New Booking Received" email whenever a
     * visitor books a call (see App\Support\Notifications\BookingNotificationRecipient).
     *
     * Leave BOOKING_NOTIFICATION_EMAIL unset to fall back to the email of the
     * Super Admin account on the admins table.
     */
    'booking_email' => env('BOOKING_NOTIFICATION_EMAIL'),

];
