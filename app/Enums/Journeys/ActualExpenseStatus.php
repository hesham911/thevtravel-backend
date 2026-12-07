<?php

namespace App\Enums\Journeys;

/**
 * What is known about one real operational expense.
 *
 * Three states rather than a nullable amount, because "nobody has found out
 * yet", "it cost nothing" and "we did not use it" are three different facts
 * and only one of them can be treated as a zero in a total.
 *
 * The dangerous case is the first. A margin report that silently reads an
 * unestablished cost as zero shows a profit the operation has not made, and
 * it reads as good news, so nobody questions it. An expense that is still
 * Pending makes the departure's actual profit incomplete on purpose.
 */
enum ActualExpenseStatus: string
{
    /** Nobody has established what this cost. Not a zero. */
    case Pending = 'pending';

    /** A real figure, which may legitimately be 0.00. */
    case Incurred = 'incurred';

    /** The service was not used at all. Contributes nothing, and is not a gap. */
    case NotIncurred = 'not_incurred';

    public function label(): string
    {
        return __('admin.journey_departure_expenses.status_'.$this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Incurred => 'success',
            self::NotIncurred => 'gray',
        };
    }

    /** Whether this state carries a figure that belongs in a total. */
    public function requiresAmount(): bool
    {
        return $this === self::Incurred;
    }

    /**
     * Whether this state leaves the departure's actual cost unknown.
     *
     * Only Pending does. A line that was deliberately not incurred is an
     * answer, and a confirmed zero is an answer; an unanswered question is
     * the one thing a total cannot absorb.
     */
    public function leavesCostUnknown(): bool
    {
        return $this === self::Pending;
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
