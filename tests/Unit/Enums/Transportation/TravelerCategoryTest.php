<?php

namespace Tests\Unit\Enums\Transportation;

use App\Enums\Transportation\TravelerCategory;
use App\Support\Pricing\AgeBandPricing;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The transfer form's traveller rows mean one thing only when the boundary
 * ages are pinned down: adults are over 12, children are 5 to 12 inclusive,
 * and young children are under 5. The four ages either side of those two
 * boundaries are the whole question — a four-year-old and a five-year-old
 * must land in different categories, and so must a twelve- and a
 * thirteen-year-old — and no age may land in two.
 */
class TravelerCategoryTest extends TestCase
{
    /** @return list<array{0: int, 1: TravelerCategory}> */
    public static function boundaryAges(): array
    {
        return [
            'newborn' => [0, TravelerCategory::YoungChild],
            'last young-child age' => [4, TravelerCategory::YoungChild],
            'first child age' => [5, TravelerCategory::Child],
            'last child age' => [12, TravelerCategory::Child],
            'first adult age' => [13, TravelerCategory::Adult],
            'grown adult' => [40, TravelerCategory::Adult],
        ];
    }

    #[DataProvider('boundaryAges')]
    public function test_each_age_belongs_to_exactly_one_category(int $age, TravelerCategory $expected): void
    {
        $this->assertSame($expected, TravelerCategory::forAge($age));

        $matches = array_filter(
            TravelerCategory::cases(),
            fn (TravelerCategory $category): bool => $age >= $category->minimumAge()
                && ($category->maximumAge() === null || $age <= $category->maximumAge()),
        );

        $this->assertCount(1, $matches, "Age {$age} must fall inside exactly one category's bounds, never two.");
    }

    public function test_the_categories_state_the_agreed_age_bounds(): void
    {
        $this->assertSame(13, TravelerCategory::Adult->minimumAge());
        $this->assertNull(TravelerCategory::Adult->maximumAge());

        $this->assertSame(5, TravelerCategory::Child->minimumAge());
        $this->assertSame(12, TravelerCategory::Child->maximumAge());

        $this->assertSame(0, TravelerCategory::YoungChild->minimumAge());
        $this->assertSame(4, TravelerCategory::YoungChild->maximumAge());
    }

    /**
     * The bounds are the pricing policy's age bands, read through the enum
     * rather than restated in it — that is what keeps a transfer's categories
     * and a journey's price brackets from drifting apart. If the two ever
     * stop agreeing, this is the test that says so.
     */
    public function test_the_bounds_come_from_the_shared_age_bands(): void
    {
        foreach (TravelerCategory::cases() as $category) {
            $this->assertSame($category->ageBand(), AgeBandPricing::bandForAge($category->minimumAge()));

            if ($category->maximumAge() !== null) {
                $this->assertSame($category->ageBand(), AgeBandPricing::bandForAge($category->maximumAge()));
            }
        }
    }

    public function test_each_category_names_the_column_it_is_counted_in(): void
    {
        $this->assertSame('adults_count', TravelerCategory::Adult->column());
        $this->assertSame('children_count', TravelerCategory::Child->column());
        $this->assertSame('young_children_count', TravelerCategory::YoungChild->column());

        // Three categories, three distinct columns: nobody is stored twice.
        $columns = array_map(fn (TravelerCategory $c): string => $c->column(), TravelerCategory::cases());
        $this->assertSame($columns, array_unique($columns));
    }

    public function test_the_categories_are_listed_oldest_first(): void
    {
        $this->assertSame(
            [TravelerCategory::Adult, TravelerCategory::Child, TravelerCategory::YoungChild],
            TravelerCategory::ordered(),
        );
    }
}
