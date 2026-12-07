<?php

namespace Tests\Feature\Journeys\Concerns;

use App\Models\Journey;
use Database\Factories\JourneyFactory;

/**
 * Editing a journey's configured operating expenses from a test.
 *
 * A journey's non-vehicle operating costs are rows with stable keys, not
 * columns, so a test that wants to change what the guide costs changes that
 * row. The factory's own rows are keyed `item_permits`, `item_meals` and
 * `item_guide` precisely so a test can name one.
 */
trait ConfiguresJourneyExpenses
{
    /** The factory's configured expense rows, by key. */
    private const EXPENSE_GUIDE = 'item_guide';

    private const EXPENSE_PERMITS = 'item_permits';

    private const EXPENSE_MEALS = 'item_meals';

    /**
     * Set one configured expense, adding it if the journey has no row with
     * that key. A null cost leaves the row in place and unconfigured, which
     * is what an expense nobody has priced looks like.
     */
    private function setExpense(Journey $journey, string $key, ?string $costEgp, ?string $basis = null): Journey
    {
        $items = $journey->operating_cost_items ?? [];
        $found = false;

        foreach ($items as $index => $item) {
            if (($item['key'] ?? null) !== $key) {
                continue;
            }

            $items[$index]['cost_egp'] = $costEgp;
            $items[$index]['basis'] = $basis ?? $item['basis'];
            $found = true;
        }

        if (! $found) {
            $items[] = JourneyFactory::expense($key, $key, $costEgp, $basis ?? 'per_traveler');
        }

        $journey->forceFill(['operating_cost_items' => array_values($items)])->save();

        return $journey->fresh();
    }

    /** Remove one configured expense entirely. */
    private function removeExpense(Journey $journey, string $key): Journey
    {
        $journey->forceFill(['operating_cost_items' => array_values(array_filter(
            $journey->operating_cost_items ?? [],
            fn (array $item): bool => ($item['key'] ?? null) !== $key,
        ))])->save();

        return $journey->fresh();
    }

    /** Replace every configured expense with exactly these. */
    private function setExpenses(Journey $journey, array $items): Journey
    {
        $journey->forceFill(['operating_cost_items' => $items])->save();

        return $journey->fresh();
    }
}
