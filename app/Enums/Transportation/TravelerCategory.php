<?php

namespace App\Enums\Transportation;

use App\Enums\AgeBand;
use App\Support\Pricing\AgeBandPricing;

/**
 * The traveller categories a transfer request is counted in, and the age
 * each one means.
 *
 * This exists because the counts used to be called adults / children /
 * infants, and "infants" was never what the operation meant by the third
 * row: it meant everyone under five, which is a toddler as much as a baby.
 * A dispatcher reading "2 infants" and a guest clicking "Infants" were
 * answering two different questions, and the only way to stop that
 * recurring is to give the categories one definition that both the form and
 * the dashboard read.
 *
 * The boundaries are NOT written here. They are the age bands the journey
 * catalogue already prices by (App\Support\Pricing\AgeBandPricing), read
 * through this enum's `ageBand()`, so a transfer's categories and a
 * journey's price brackets cannot drift apart: change the policy in one
 * place and both follow. Nothing here prices anything — a transfer's fare
 * is typed by an operator, and these counts only ever tell the dispatcher
 * how many seats and how much luggage to send.
 *
 * The bands are contiguous and non-overlapping, which is what guarantees
 * nobody is counted twice: an eleven-year-old is a Child and cannot also be
 * an Adult or a YoungChild.
 */
enum TravelerCategory: string
{
    /** Older than 12. */
    case Adult = 'adult';

    /** 5 to 12 inclusive. */
    case Child = 'child';

    /** Under 5. */
    case YoungChild = 'young_child';

    /** The booking column this category is counted in. */
    public function column(): string
    {
        return match ($this) {
            self::Adult => 'adults_count',
            self::Child => 'children_count',
            self::YoungChild => 'young_children_count',
        };
    }

    /** The public API field a guest submits this count as. */
    public function requestField(): string
    {
        return $this->column();
    }

    /** The pricing band whose age bounds define this category. */
    public function ageBand(): AgeBand
    {
        return match ($this) {
            self::Adult => AgeBand::Adult,
            self::Child => AgeBand::Child,
            self::YoungChild => AgeBand::Infant,
        };
    }

    /** The youngest age in this category. */
    public function minimumAge(): int
    {
        return self::boundsFor($this->ageBand())['min_age'];
    }

    /** The oldest age in this category, or null where it has no upper bound. */
    public function maximumAge(): ?int
    {
        return self::boundsFor($this->ageBand())['max_age'];
    }

    /**
     * The category a traveller of this age belongs to — one, always, because
     * the underlying bands cover every age without overlapping.
     */
    public static function forAge(int $age): self
    {
        $band = AgeBandPricing::bandForAge($age);

        foreach (self::cases() as $category) {
            if ($category->ageBand() === $band) {
                return $category;
            }
        }

        // Unreachable while every AgeBand has a category above; stated so a
        // band added later fails loudly instead of being silently uncounted.
        throw new \LogicException("No traveller category covers the age band [{$band->value}].");
    }

    /**
     * Every category in the order a form and a summary list them: oldest
     * first, which is how the booking panel's counters read.
     *
     * @return list<self>
     */
    public static function ordered(): array
    {
        return [self::Adult, self::Child, self::YoungChild];
    }

    /**
     * @return array{min_age: int, max_age: int|null}
     */
    private static function boundsFor(AgeBand $band): array
    {
        foreach (AgeBandPricing::bands() as $bounds) {
            if ($bounds['band'] === $band) {
                return ['min_age' => $bounds['min_age'], 'max_age' => $bounds['max_age']];
            }
        }

        throw new \LogicException("The age band [{$band->value}] has no bounds in the pricing policy.");
    }
}
