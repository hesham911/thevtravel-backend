<?php

namespace App\Models;

use App\Enums\AgeBand;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One child on a journey booking, with the age they were priced at.
 *
 * Nothing identifies the child: an age, optionally a birth date, and the
 * price band that age fell in. The booking asks for no name and no document.
 *
 * `age_source` records where the age came from, because the price depends on
 * the age on the journey date. A birth date is evaluated against that date
 * exactly; a stated age is taken as the age on that date, as the public API
 * says in as many words.
 */
class JourneyBookingChild extends Model
{
    use HasFactory;

    /** A birth date was supplied and the age was computed for the travel date. */
    public const AGE_FROM_DATE_OF_BIRTH = 'date_of_birth';

    /** Only an age was supplied, taken as the age on the travel date. */
    public const AGE_STATED = 'stated';

    protected $fillable = [
        'journey_booking_id',
        'age',
        'date_of_birth',
        'age_source',
        'age_band',
        'price_amount',
        'position',
    ];

    protected function casts(): array
    {
        return [
            'age' => 'integer',
            'date_of_birth' => 'date',
            'age_band' => AgeBand::class,
            'position' => 'integer',
            // Not cast to float: prices stay decimal strings so the money
            // helpers can do exact arithmetic on them.
        ];
    }

    /** @return BelongsTo<JourneyBooking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(JourneyBooking::class, 'journey_booking_id');
    }

    public function travelsFree(): bool
    {
        return $this->age_band === AgeBand::Infant;
    }
}
