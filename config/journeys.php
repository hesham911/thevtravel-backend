<?php

/**
 * Operating constraints for the journey booking model.
 *
 * These are the fleet the operation currently runs, not domain law. A
 * sixteen-seat ceiling is what today's largest minibus holds; the day a
 * larger one is hired the figure changes here and the pricing, the
 * validation, the Filament preview and the departure capacity checks all
 * follow, because none of them restates it.
 *
 * Party sizes and vehicle capacities are kept as two separate facts. A
 * microbus seats up to eight whoever is in it, while a Group BOOKING starts
 * at four — the first is the vehicle, the second is the commercial rule, and
 * conflating them is how a four-seat minimum ends up enforced on a vehicle
 * capacity check.
 *
 * Capacities exclude the driver.
 */
return [

    'operational_timezone' => 'Africa/Cairo',

    /*
    |--------------------------------------------------------------------------
    | Party sizes
    |--------------------------------------------------------------------------
    |
    | Every traveller counts, infants included: they occupy a seat and they
    | eat the lunch that was bought for them.
    |
    */

    'party' => [
        'private_min' => 1,
        'private_max' => 3,
        'group_min' => 4,
        'group_max' => 16,
    ],

    /*
    |--------------------------------------------------------------------------
    | Vehicles
    |--------------------------------------------------------------------------
    |
    | One vehicle per departure. There is no multi-vehicle allocation and no
    | fleet inventory here: a category decides which configured cost applies,
    | and nothing in this application tracks a particular van or its driver.
    |
    */

    'vehicles' => [
        'private_car' => ['min_capacity' => 1, 'max_capacity' => 3],
        'microbus' => ['min_capacity' => 1, 'max_capacity' => 8],
        'minibus' => ['min_capacity' => 9, 'max_capacity' => 16],
    ],

    /*
    |--------------------------------------------------------------------------
    | Quote freshness
    |--------------------------------------------------------------------------
    |
    | How long a quote the customer was shown stays acceptable at submission.
    | Past it the booking is refused and a fresh quote is returned for them
    | to review, rather than being charged a figure they never saw.
    |
    */

    'quote_ttl_minutes' => 30,

    /*
    |--------------------------------------------------------------------------
    | Preview base URL
    |--------------------------------------------------------------------------
    |
    | The frontend THIS installation is paired with — where an administrator's
    | "preview saved journey" link goes.
    |
    | Deliberately not config('seo.public_base_url'). That one names the site
    | search engines index, which is the production domain in every
    | environment, on purpose: a sitemap or canonical URL generated anywhere
    | must still point at the real site. A preview link is the opposite kind
    | of URL. It is interactive, it carries a preview token this installation
    | signed with its own APP_KEY, and it names a journey that is very often
    | unpublished — so sending it to production meant a token production
    | cannot decrypt, a preview that silently failed, and a draft journey's
    | slug plus a local signed token landing in production's request logs.
    |
    | Resolved from FRONTEND_URL, which every environment already sets to the
    | site it actually runs against (localhost in development, the live site
    | in production), so production previews keep working unchanged and no
    | environment branches on app()->environment().
    |
    */

    'preview_base_url' => rtrim(
        env('JOURNEY_PREVIEW_BASE_URL', env('FRONTEND_URL', env('APP_URL', 'http://localhost'))),
        '/'
    ),

];
