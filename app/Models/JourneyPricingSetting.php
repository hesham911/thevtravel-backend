<?php

namespace App\Models;

use App\Support\Pricing\Egp;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The journey module's one pricing settings row — currently just the
 * exchange rate between the cost currency and the selling currency.
 *
 * The single row is created by the create-table migration and only ever
 * updated afterwards; current() is the one place that assumption lives.
 *
 * `egp_per_usd` null means NOT CONFIGURED, and callers must treat it as
 * such. It is never defaulted: a guessed rate produces a price that looks
 * right, which is how an unconfigured system sells a day out at half of what
 * it costs. Quoting refuses while the rate is null (see
 * JourneyCostPricing).
 *
 * The rate is read at the moment of quoting and nowhere else. Every booking
 * stores the rate it was priced at, so changing this value moves future
 * quotes only and can never alter a price a customer was given.
 */
class JourneyPricingSetting extends Model
{
    protected $fillable = [
        'egp_per_usd',
        'updated_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            // Deliberately a string: every calculation it feeds is BCMath on
            // decimal strings, and a float rate would reintroduce the drift
            // the rest of the pricing path is built to avoid.
            'egp_per_usd' => 'string',
        ];
    }

    public static function current(): self
    {
        return static::query()->findOrFail(1);
    }

    /** @return BelongsTo<Admin, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'updated_by_admin_id');
    }

    /**
     * The configured rate as a decimal string, or null when none is set. A
     * rate of zero or less is treated as unconfigured rather than used: it
     * would make the conversion meaningless and there is no sane reading of
     * it.
     */
    public static function egpPerUsd(): ?string
    {
        $rate = Egp::parseRate(static::current()->egp_per_usd);

        if ($rate === null || bccomp($rate, '0', Egp::RATE_SCALE) <= 0) {
            return null;
        }

        return $rate;
    }

    public static function isExchangeRateConfigured(): bool
    {
        return static::egpPerUsd() !== null;
    }
}
