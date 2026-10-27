<?php

namespace App\Actions\Transportation;

use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\Admin;
use App\Models\TransportationSetting;
use App\Support\Transportation\Money;

/**
 * Sets the one commission percentage every driver is paid at.
 *
 * The only way the rate is ever written. Authorization is checked here and
 * not only on the settings page: this value decides what every future
 * completion pays a driver, so the rule has to hold whichever caller asks.
 *
 * The change applies to FUTURE completions only. Every booking already
 * completed carries its own snapshot of the percentage and the amount, so
 * nothing this action does can alter a historical earning — which is why a
 * rate can be corrected without an accountant having to rebuild past
 * months.
 *
 * Null is accepted and means "not configured": an administrator can take the
 * rate back out, and completion then refuses until a rate is set again
 * rather than paying 0%. The old and new values go into the trail, because
 * "when did the commission change, and from what" is the first question
 * asked when a driver disputes a statement.
 */
class UpdateTransportationCommissionSettings
{
    public function handle(Admin $admin, int|float|string|null $percentage): TransportationSetting
    {
        if (! $admin->can('update', TransportationSetting::class)) {
            throw TransportationFinanceException::unauthorized();
        }

        $value = Money::parse($percentage);

        if ($value !== null && (Money::isNegative($value) || Money::greaterThan($value, '100'))) {
            throw TransportationFinanceException::commissionPercentageOutOfRange();
        }

        $setting = TransportationSetting::current();
        $previous = Money::parse($setting->driver_commission_percentage);

        $setting->forceFill([
            'driver_commission_percentage' => $value,
            'updated_by_admin_id' => $admin->getKey(),
        ])->save();

        activity('transportation')
            ->performedOn($setting)
            ->causedBy($admin)
            ->withProperties([
                'previous_percentage' => $previous,
                'new_percentage' => $value,
            ])
            ->log('transportation_settings.commission_updated');

        return $setting->refresh();
    }
}
