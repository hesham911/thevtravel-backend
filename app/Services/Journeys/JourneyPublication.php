<?php

namespace App\Services\Journeys;

use App\Models\Journey;
use App\Support\Localization\PublicLocales;
use App\Support\Pricing\Egp;
use Illuminate\Validation\ValidationException;

/**
 * What a journey must have before the public may see it, and what must still
 * hold every time one is quoted.
 *
 * Every requirement here is a requirement of the general business model, and
 * none of them can be satisfied or escaped by what a particular journey is
 * called. A balloon flight, a museum choice and a desert lunch are rows an
 * administrator configured; the application knows that a journey has
 * expenses, a vehicle, a markup and — where one applies — a restricted
 * activity governed by an approved policy. It does not know which journey is
 * which, and nothing is published or refused on the strength of a slug.
 *
 * The split between the two methods is deliberate. blockers() is everything
 * publication needs, content and media included. commercialBlockers() is the
 * subset that must ALSO hold at quote time, because an already published
 * journey whose policy was withdrawn or whose restricted activity was
 * removed must stop being sold without waiting for somebody to unpublish it.
 */
class JourneyPublication
{
    /**
     * The per-language text a journey may not be published without, in the
     * order the Content tab lays the fields out.
     *
     * @var list<string>
     */
    private const TRANSLATED_FIELDS = [
        'title', 'short_description', 'overview', 'duration_label', 'image_alt', 'meta_title', 'meta_description',
    ];

    /**
     * The activity policy fields an approval-governed journey needs, and the
     * label the policy form puts on each one.
     *
     * @var array<string, string>
     */
    private const POLICY_FIELDS = [
        'eligibility' => 'journey_setup.eligibility',
        'weather' => 'journey_setup.weather',
        'cancellation' => 'journey_setup.cancellation',
        'behavior' => 'journey_setup.activity_behavior',
        'approved' => 'journey_setup.policy_approved',
    ];

    /**
     * Everything still missing before this journey may be published, grouped
     * the way the owner works: a heading they recognise, where on the edit
     * screen to go, and the items themselves in their own words.
     *
     * This is the one implementation. blockers() flattens it, so the readiness
     * panel on the edit screen, the reason a refused Publish gives, and the
     * check that actually permits the write cannot disagree about whether a
     * journey is publishable.
     *
     * Why grouping rather than one flat list. The flat list named database
     * columns and locale codes — `meta_title (fr)` — and a journey missing its
     * six languages produced forty-four of them on one line. An owner reading
     * that could not tell which language was short of what, nor where to type
     * it. The groups are the form's own structure: one per language, then the
     * journey's details, its photographs, its itinerary, its pricing and its
     * activity policy.
     *
     * @return list<array{heading: string, where: string, items: list<string>}>
     */
    public function readiness(Journey $journey): array
    {
        $groups = [];
        $stops = $journey->itineraryStops()->get();

        // One group per language, because that is one visit to one language
        // tab: everything the group names is typed on the screen the `where`
        // line points at.
        foreach (PublicLocales::all() as $locale) {
            $items = [];

            foreach (self::TRANSLATED_FIELDS as $field) {
                if (blank($journey->getTranslation($field, $locale, false))) {
                    $items[] = __('admin.journeys.field_'.$field);
                }
            }

            foreach ($stops as $stop) {
                if (blank($stop->getTranslation('title', $locale, false))) {
                    // Named once however many stops are short of a title: the
                    // owner opens the itinerary in that language and fills in
                    // what is blank, and a line per stop would bury the rest.
                    $items[] = __('journey_setup.itinerary_stop_titles');

                    break;
                }
            }

            $language = PublicLocales::nativeName($locale);

            $groups[] = [
                'heading' => __('journey_setup.group_text', ['language' => $language]),
                'where' => __('journey_setup.where_text', ['language' => $language]),
                'items' => $items,
            ];
        }

        $groups[] = [
            'heading' => __('journey_setup.group_details'),
            'where' => __('journey_setup.where_details'),
            'items' => $journey->destination_id === null ? [__('journey_setup.destination')] : [],
        ];

        $groups[] = [
            'heading' => __('journey_setup.group_media'),
            'where' => __('journey_setup.where_media'),
            'items' => $journey->hasMedia('cover') ? [] : [__('journey_setup.cover')],
        ];

        $groups[] = [
            'heading' => __('journey_setup.group_itinerary'),
            'where' => __('journey_setup.where_itinerary'),
            'items' => $stops->count() < 2 ? [__('journey_setup.itinerary')] : [],
        ];

        $pricing = [];

        // At least one party size this journey can legitimately be sold to.
        // Not every vehicle category: a journey priced for a microbus but
        // not a minibus is a normal, sellable journey, and demanding all
        // three would make the larger vehicle a publication requirement
        // nobody has agreed a price for.
        if (app(JourneyCostPricing::class)->bookableSizes($journey) === []) {
            $pricing[] = __('journey_setup.costs');
        }

        $extras = app(JourneyExtras::class);

        foreach ([...$extras->mandatoryItems($journey), ...$extras->optionalItems($journey)] as $component) {
            if (($component['enabled'] ?? false) && Egp::parse($component['cost_egp'] ?? null) === null) {
                // By the name the owner gave it, as the pricing preview says
                // it. The stable key is identity and has never been on their
                // screen; telling them `item_7f3a9c` has no cost names a row
                // they cannot find.
                $pricing[] = __('journey_setup.cost').': '.self::itemName($component);
            }
        }

        $groups[] = [
            'heading' => __('journey_setup.group_pricing'),
            'where' => __('journey_setup.where_pricing'),
            'items' => $pricing,
        ];

        $groups[] = [
            'heading' => __('journey_setup.group_policy'),
            'where' => __('journey_setup.where_policy'),
            'items' => $this->commercialBlockers($journey),
        ];

        return array_values(array_filter($groups, fn (array $group): bool => $group['items'] !== []));
    }

    /**
     * Everything still missing, flat and in the administrator's own words —
     * every item readiness() names, without its group.
     *
     * @return list<string>
     */
    public function blockers(Journey $journey): array
    {
        return array_merge(...array_map(
            fn (array $group): array => $group['items'],
            [...$this->readiness($journey), ['items' => []]],
        ));
    }

    /**
     * Requirements that must also hold when quoting an already published
     * journey.
     *
     * @return list<string>
     */
    public function commercialBlockers(Journey $journey): array
    {
        $missing = [];
        $policy = $journey->activity_policy ?? [];

        // The operator has paused the activity — weather, a closure, a
        // supplier. Nothing is unpublished; it simply stops being quoted.
        if (($policy['unavailable'] ?? false) === true) {
            $missing[] = __('journey_setup.weather_unavailable');
        }

        // A journey whose activity needs an approved policy may not be sold
        // until that policy is complete and the owner has approved it.
        // Driven entirely by the administrator's own toggle: there is no
        // journey the application decides this about on its behalf.
        if (($policy['required'] ?? false) === true) {
            // Named as the policy form names them. `behavior: cancellation`
            // told the owner a column was empty; "Approved cancellation /
            // rescheduling policy" tells them which field to fill in.
            foreach (self::POLICY_FIELDS as $field => $label) {
                if (empty($policy[$field])) {
                    $missing[] = __('journey_setup.activity_required').': '.__($label);
                }
            }

            // The policy restricts an activity, so there has to be one, it
            // has to be enabled, and it has to be priced. Which row it is
            // comes from the policy's own `item_key` — never from the
            // journey's identity, and never from a name an administrator
            // might translate or correct.
            if (! app(JourneyExtras::class)->isActivityOfferable($journey)) {
                $missing[] = __('journey_setup.activity_item_missing');
            }
        }

        return $missing;
    }

    /**
     * The same predicate in SQL, for the bounded catalogue price query.
     *
     * A second implementation of one rule, which is a cost: it is here only
     * because the catalogue prices and sorts every published journey in the
     * database rather than in PHP. JourneyFlexiblePricingTest holds the two
     * to the same answers, so a change to one that is not made to the other
     * fails rather than quietly serving a different catalogue.
     */
    public static function commercialSql(): string
    {
        $text = static fn (string $key): string => "JSON_UNQUOTE(JSON_EXTRACT(activity_policy, '$.$key'))";

        $requirements = [];
        foreach (['eligibility', 'weather', 'cancellation', 'behavior'] as $key) {
            $requirements[] = 'COALESCE('.$text($key).", '') <> ''";
        }
        $requirements[] = $text('approved')." = 'true'";
        $policy = implode(' AND ', $requirements);

        // The list the governed activity must be in, chosen by the policy's
        // own behavior — exactly as JourneyExtras::activityItem() chooses it.
        $source = 'CASE WHEN '.$text('behavior')." = 'optional' THEN booking_options"
            .' ELSE COALESCE(operating_cost_items, JSON_ARRAY()) END';

        $columns = "COLUMNS (code VARCHAR(64) PATH '$.key', enabled INT PATH '$.enabled',"
            ." cost DECIMAL(15,2) PATH '$.cost_egp' NULL ON EMPTY,"
            ." sale DECIMAL(15,2) PATH '$.selling_price_usd' NULL ON EMPTY)";

        $activity = "EXISTS (SELECT 1 FROM JSON_TABLE(COALESCE($source, JSON_ARRAY()), '$[*]' $columns) AS activity"
            .' WHERE code = '.$text('item_key').' AND enabled = 1 AND cost IS NOT NULL'
            .' AND ('.$text('behavior')." <> 'optional' OR sale IS NOT NULL))";

        return 'COALESCE('.$text('unavailable').", 'false') <> 'true'"
            .' AND (COALESCE('.$text('required').", 'false') <> 'true' OR ($policy AND $activity))";
    }

    /**
     * The one check that permits a journey to be published. Every caller goes
     * through it, including the Publish action after it has already shown the
     * owner what is missing — so a configuration that went stale between the
     * page loading and the button being pressed is still refused here.
     */
    public function assertReady(Journey $journey): void
    {
        $missing = $this->blockers($journey);
        if ($missing !== []) {
            throw ValidationException::withMessages([
                'data.status' => __('journey_setup.publication_blocked').': '.implode(' • ', $missing),
            ]);
        }
    }

    /** An expense row's name in the current locale, however little it has. */
    private static function itemName(array $component): string
    {
        return $component['label'][app()->getLocale()]
            ?? $component['label']['en']
            ?? __('journey_setup.unnamed_expense');
    }
}
