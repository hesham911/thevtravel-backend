<?php

namespace App\Enums;

/**
 * The traveller age bands a journey's price is derived for. The bands
 * themselves — their boundaries and what each one pays — are policy and
 * live in one place only: App\Support\Pricing\AgeBandPricing.
 *
 * Deliberately not named after the booking dialog's traveller rows
 * (adults / children / infants): those are an input control the frontend
 * already ships with its own age captions, and this phase does not change
 * it. These are pricing bands.
 */
enum AgeBand: string
{
    /** Under 5. Travels free. */
    case Infant = 'infant';

    /** 5 to 12 inclusive. Half the adult price. */
    case Child = 'child';

    /** Over 12. The full adult price. */
    case Adult = 'adult';

    /**
     * The band in the administrator's language.
     *
     * The boundaries are NOT repeated here. They are policy, they live in
     * AgeBandPricing, and a label that restated them would be a second
     * place for them to be wrong — the translation names the band and the
     * age range is shown beside the figure where it matters.
     */
    public function label(): string
    {
        return __('admin.age_bands.'.$this->value);
    }
}
