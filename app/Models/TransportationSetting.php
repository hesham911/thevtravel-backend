<?php

namespace App\Models;

use App\Support\Transportation\Money;
use Database\Factories\TransportationSettingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The transportation module's one settings row — currently just the global
 * driver commission percentage.
 *
 * The single row is created by the create-table migration and only ever
 * updated afterwards; current() is the one place that assumption lives.
 *
 * `driver_commission_percentage` null means NOT CONFIGURED, and callers must
 * treat it as such. It is never defaulted to 0: a 0% rate is a business
 * decision somebody has to make, and guessing it would silently write a
 * driver's earnings away at the moment a trip is completed.
 */
class TransportationSetting extends Model
{
    /** @use HasFactory<TransportationSettingFactory> */
    use HasFactory;

    protected $fillable = [
        'driver_commission_percentage',
        'updated_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'driver_commission_percentage' => 'decimal:2',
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
     * The configured percentage as a decimal string, or null when none is
     * configured. A string rather than a float because every calculation it
     * feeds is done with BCMath.
     */
    public static function commissionPercentage(): ?string
    {
        return Money::parse(static::current()->driver_commission_percentage);
    }

    public static function isCommissionConfigured(): bool
    {
        return static::commissionPercentage() !== null;
    }
}
