<?php

namespace App\Services\Journeys;

use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Enums\Journeys\JourneyDepartureStatus;
use App\Models\JourneyDeparture;
use App\Support\Journeys\JourneyBusinessDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** Shared dashboard/list scopes. Derived filters resolve before SQL pagination. */
class JourneyOperationalQueries
{
    /** @var array<string, list<int>> */
    private array $matches = [];

    public function flush(): void
    {
        $this->matches = [];
    }

    public static function pending(Builder $query): Builder
    {
        return $query->whereIn('status', [JourneyBookingStatus::Pending, JourneyBookingStatus::InReview]);
    }

    /** Same type/party bounds as AssignBookingToDeparture, with commercial confirmation. */
    public static function awaitingDeparture(Builder $query): Builder
    {
        return $query->where('status', JourneyBookingStatus::Confirmed)
            ->whereNull('journey_departure_id')
            ->where(function (Builder $query): void {
                foreach (JourneyBookingType::cases() as $type) {
                    $query->orWhere(fn (Builder $query): Builder => $query
                        ->where('booking_type', $type)
                        ->whereRaw('(adults_count + children_count) BETWEEN ? AND ?', [
                            $type->minTravelers(), $type->maxTravelers(),
                        ]));
                }
            });
    }

    public static function today(Builder $query): Builder
    {
        return $query->where('status', '!=', JourneyDepartureStatus::Cancelled)
            ->whereDate('departure_date', JourneyBusinessDate::today()->toDateString());
    }

    public static function upcoming(Builder $query): Builder
    {
        return $query->whereNotIn('status', [JourneyDepartureStatus::Cancelled, JourneyDepartureStatus::Completed])
            ->whereDate('departure_date', '>=', JourneyBusinessDate::today()->toDateString());
    }

    public static function nextTwoDays(Builder $query): Builder
    {
        return $query->where('status', '!=', JourneyDepartureStatus::Cancelled)
            ->whereBetween('departure_date', [JourneyBusinessDate::today()->toDateString(), JourneyBusinessDate::today()->addDay()->toDateString()]);
    }

    public function needingPreparation(Builder $query): Builder
    {
        return $query->whereKey($this->derivedIds('preparation'));
    }

    public function unresolvedExpenses(Builder $query, bool $completedOnly = false): Builder
    {
        return $query->whereKey($this->derivedIds('expenses'))
            ->when($completedOnly, fn (Builder $query): Builder => $query->where('status', JourneyDepartureStatus::Completed));
    }

    /**
     * Bounded hydration, retaining only IDs; no alternate SQL business rules.
     * Scope: all active dates, including overdue operations. The workspace
     * memo shares service results with visible rows in this request.
     *
     * @return list<int>
     */
    private function derivedIds(string $kind): array
    {
        if (isset($this->matches[$kind])) {
            return $this->matches[$kind];
        }

        $ids = [];
        $workspace = app(JourneyDepartureWorkspace::class);
        JourneyDeparture::query()
            ->whereNotIn('status', $kind === 'preparation'
                ? [JourneyDepartureStatus::Completed, JourneyDepartureStatus::Cancelled]
                : [JourneyDepartureStatus::Cancelled])
            ->with(['journey', 'bookings.children', 'expenses'])
            ->chunkById(100, function (Collection $departures) use (&$ids, $workspace, $kind): void {
                foreach ($departures as $departure) {
                    $matches = $kind === 'preparation'
                        ? ! $workspace->isReady($departure)
                        : ! $workspace->isReconciliationComplete($departure);
                    if ($matches) {
                        $ids[] = (int) $departure->getKey();
                    }
                }
            });

        return $this->matches[$kind] = $ids;
    }
}
