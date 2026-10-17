<?php

/*
 * The internal "New Booking Received" notice sent to the company when a
 * visitor books a call (see App\Mail\NewBookingMail). Rendered in the
 * application's default locale, never in the visitor's — the request locale
 * must not decide what language the company reads its own notices in.
 */

return [

    'subject' => 'New Booking Received',
    'heading' => 'New booking received',
    'intro' => 'A visitor booked a call from the website. The details they submitted are below.',
    'action' => 'View booking in dashboard',
    'minutes' => '{1} :count minute|[2,*] :count minutes',

    'fields' => [
        'reference' => 'Booking reference',
        'full_name' => 'Name',
        'email' => 'Email',
        'phone_number' => 'Phone',
        'scheduled_at' => 'Requested date & time',
        'duration_minutes' => 'Duration',
        'notes' => 'Notes',
    ],

];
