<?php

namespace App\Actions\Journeys;

use App\Exceptions\Journeys\JourneyFinanceException;
use App\Models\Admin;
use App\Models\JourneyPricingSetting;
use App\Support\Pricing\Egp;

/**
 * Sets the one exchange rate every journey price is calculated through.
 *
 * The only way the rate is ever written. Authorization is checked here and
 * not only on the settings page: this number decides what every future
 * quote comes to, so the rule has to hold whichever caller asks.
 *
 * The change applies to FUTURE quotes only. Every booking already taken
 * stores the rate it was priced at (see journey_bookings.egp_per_usd_used),
 * so nothing this action does can alter a price a customer was given —
 * which is why a wrong rate can be corrected without anybody having to
 * reconcile past bookings.
 *
 * Null is accepted and means "not configured": an administrator can take the
 * rate back out, and quoting then refuses until one is set again rather than
 * guessing. Zero and negative are refused outright, because there is no
 * reading of them that produces a price.
 *
 * The old and new values go into the trail. "When did the rate change, and
 * from what" is the first question asked when two bookings a day apart came
 * out at different prices.
 */
class UpdateJourneyPricingSettings
{
    public function handle(Admin $admin, int|float|string|null $egpPerUsd): JourneyPricingSetting
    {
        if (! $admin->can('update', JourneyPricingSetting::class)) {
            throw JourneyFinanceException::pricingUnauthorized();
        }

        $value = Egp::parseRate($egpPerUsd);

        // Zero is not "free dollars", it is a division by zero. Negative is
        // not a direction, it is a typo. Both are refused rather than
        // stored and discovered at the next quote.
        if ($value !== null && bccomp($value, '0', Egp::RATE_SCALE) <= 0) {
            throw JourneyFinanceException::exchangeRateOutOfRange();
        }

        $setting = JourneyPricingSetting::current();
        $previous = Egp::parseRate($setting->egp_per_usd);

        $setting->forceFill([
            'egp_per_usd' => $value,
            'updated_by_admin_id' => $admin->getKey(),
        ])->save();

        activity('journeys')
            ->performedOn($setting)
            ->causedBy($admin)
            ->withProperties([
                'previous_egp_per_usd' => $previous,
                'new_egp_per_usd' => $value,
            ])
            ->log('journey_pricing.exchange_rate_updated');

        return $setting->refresh();
    }
}
