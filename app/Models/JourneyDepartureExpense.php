<?php

namespace App\Models;

use App\Enums\Journeys\ActualExpenseStatus;
use App\Support\Pricing\Egp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One real expense incurred running a departure, in EGP.
 *
 * Itemised because the budget is. An administrator defines whatever expense
 * items a journey really has, so the realised side has to be able to answer
 * line by line; four fixed columns and a bucket called "extra" could not,
 * which made the actual cost report incomparable with the budget it existed
 * to test.
 *
 * What is deliberately NOT here: the combined transportation fee and the
 * guide fee. Each is an agreed obligation on the departure with its own
 * settlement record, and entering either again as an expense would subtract
 * the same money twice — the exact defect this whole correction is about.
 * `JourneyDepartureCosting` counts each real-world cost once, and this
 * table is only one of its three sources.
 *
 * `label` is frozen, not resolved. A completed departure's report must read
 * the same in a year, by which time the configured item may be renamed or
 * gone. `item_key` keeps the link to the budget line regardless.
 */
class JourneyDepartureExpense extends Model
{
    use HasFactory;

    /**
     * Written only by the actions in App\Actions\Journeys. The departure it
     * belongs to is not fillable: moving an expense between operations would
     * move money between two margin reports.
     */
    protected $fillable = [
        'item_key',
        'label',
        'status',
        'amount_egp',
        'incurred_on',
        'notes',
        'recorded_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => ActualExpenseStatus::class,
            // A decimal string, not a float: this is summed against figures
            // that are BCMath throughout.
            'amount_egp' => 'string',
            'incurred_on' => 'date',
        ];
    }

    /** @return BelongsTo<JourneyDeparture, $this> */
    public function departure(): BelongsTo
    {
        return $this->belongsTo(JourneyDeparture::class, 'journey_departure_id');
    }

    /** @return BelongsTo<Admin, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'recorded_by_admin_id');
    }

    /**
     * What this line contributes to the realised total.
     *
     * Zero for an expense that was not incurred, which is an answer. Zero
     * for a Pending line too — but a caller must never reach this without
     * first asking `leavesCostUnknown()`, because the total of a set
     * containing an unanswered question is not a number.
     */
    public function contributionEgp(): string
    {
        return $this->status === ActualExpenseStatus::Incurred
            ? Egp::of($this->amount_egp)
            : Egp::ZERO;
    }

    /** Whether this line leaves the departure's realised cost unknown. */
    public function leavesCostUnknown(): bool
    {
        return $this->status->leavesCostUnknown();
    }

    /** Whether this expense was planned in the journey's budget. */
    public function isPlanned(): bool
    {
        return $this->item_key !== null;
    }

    /**
     * Lines that carry a figure — what a realised total is summed over.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeIncurred(Builder $query): Builder
    {
        return $query->where('status', ActualExpenseStatus::Incurred->value);
    }
}
