<?php

namespace App\Support\Journeys;

use App\Models\Journey;
use App\Support\Localization\PublicLocales;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * A journey as an administrator should read it.
 *
 * Every selector, table and detail view in the panel used to name a journey
 * by its slug — `luxor-day-trip-from-hurghada` — so taking a booking over
 * the telephone meant recognising a URL. The journey's actual title was
 * stored all along, in six languages, and nothing was asking for it.
 *
 * One resolver for all of them, because five screens that each work the
 * title out for themselves is five chances to disagree about which
 * language, which fallback, and what to do when the title is blank.
 *
 * The language order
 * ------------------
 * The panel's own language first, then the stored content languages in their
 * configured order. The admin panel is English and Arabic; journey content
 * is English, French, German, Russian, Chinese and Ukrainian, and Arabic is
 * deliberately NOT among them — so an Arabic administrator reads the English
 * title, exactly as they do today. Adding Arabic to the journey content
 * locales is a separate decision with a public consequence, and it is not
 * taken here.
 *
 * The slug is a last resort, never a label. A journey with no title in any
 * language still has to be selectable, and its slug is the only thing left
 * to call it. Where two journeys would otherwise read identically the slug
 * comes back as a disambiguator — on both of them, so neither is the odd
 * one out.
 *
 * The key is never shown and never changes: the id remains the value a
 * select submits, and no stored slug, public route or API payload is
 * affected by anything here.
 */
class JourneyLabel
{
    /** The title to show for one journey, or its slug if it has none. */
    public static function for(Journey $journey): string
    {
        foreach ([app()->getLocale(), ...PublicLocales::stored()] as $locale) {
            $title = $journey->getTranslation('title', $locale, false);

            if (filled($title)) {
                return (string) $title;
            }
        }

        return (string) $journey->slug;
    }

    /**
     * The title with the slug beside it — for the one screen where an
     * operator may genuinely need the address, and for disambiguation.
     */
    public static function withSlug(Journey $journey): string
    {
        $label = self::for($journey);

        return $label === (string) $journey->slug ? $label : $label.' ('.$journey->slug.')';
    }

    /**
     * Journeys as select options: id to title, ordered by the title the
     * administrator is reading rather than by the slug they are not.
     *
     * @param  Builder<Journey>|null  $query  defaults to published journeys only
     * @return array<int, string>
     */
    public static function options(?Builder $query = null): array
    {
        $journeys = ($query ?? Journey::query()->published())->get();

        return self::disambiguate($journeys);
    }

    /**
     * Labels for a set of journeys, with the slug appended to any title
     * that more than one of them answers to.
     *
     * @param  Collection<int, Journey>  $journeys
     * @return array<int, string>
     */
    public static function disambiguate(Collection $journeys): array
    {
        $labels = $journeys->mapWithKeys(fn (Journey $journey): array => [
            $journey->getKey() => self::for($journey),
        ]);

        $duplicated = $labels->duplicates()->values()->all();

        $options = $journeys->mapWithKeys(fn (Journey $journey): array => [
            $journey->getKey() => in_array($labels[$journey->getKey()], $duplicated, true)
                ? self::withSlug($journey)
                : $labels[$journey->getKey()],
        ])->all();

        asort($options, SORT_NATURAL | SORT_FLAG_CASE);

        return $options;
    }
}
