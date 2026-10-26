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
}
