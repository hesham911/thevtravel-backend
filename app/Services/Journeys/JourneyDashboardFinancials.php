<?php

namespace App\Services\Journeys;

use App\DTOs\Transportation\DriverBalances;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyDepartureStatus;
use App\Models\Driver;
use App\Models\DriverMonthlyStatement;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Services\Transportation\DriverLedger;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/** Request-scoped presentation totals, delegating money to its existing owners. */
class JourneyDashboardFinancials
{
    /** @var array<int, DriverBalances> */
    private array $drivers = [];

    /** @var array{outstanding: string, unknown: int, ids: list<int>}|null */
    private ?array $customers = null;

    /** @var array{amount: string, ids: list<int>}|null */
    private ?array $guides = null;

    public function flush(): void
    {
        $this->customers = null;
        $this->guides = null;
        $this->drivers = [];
    }

    /** @return array{outstanding: string, unknown: int, ids: list<int>} */
    public function customers(): array
    {
        $this->authorizeJourneyFinancials();
        $total = Money::ZERO;
        $ids = [];
        if ($this->customers !== null) {
            return $this->customers;
        }
        $unknown = 0;
        JourneyBooking::query()->whereIn('status', [JourneyBookingStatus::Confirmed, JourneyBookingStatus::Completed])
            ->with('customerCollections')
            ->chunkById(100, function (Collection $bookings) use (&$total, &$unknown, &$ids): void {
                foreach ($bookings as $booking) {
                    if ($booking->final_price_amount === null) {
                        $unknown++;

                        continue;
                    }
                    $amount = $booking->outstandingCustomerAmount();
                    $total = Money::add($total, $amount);
                    if (Money::isPositive($amount)) {
                        $ids[] = (int) $booking->id;
                    }
                }
            });

        return $this->customers = ['outstanding' => $total, 'unknown' => $unknown, 'ids' => $ids];
    }

    /** Applicable, assigned, agreed and unpaid: same eligibility as RecordTourGuidePayment. */
    public function guides(): string
    {
        return $this->guideObligations()['amount'];
    }

    /** @return array{amount: string, ids: list<int>} */
    public function guideObligations(): array
    {
        $this->authorizeJourneyFinancials();
        $total = Egp::ZERO;
        $ids = [];
        if ($this->guides !== null) {
            return $this->guides;
        }
        JourneyDeparture::query()->where('status', '!=', JourneyDepartureStatus::Cancelled)
            ->whereNotNull('tour_guide_id')->whereNotNull('agreed_guide_fee_egp')->whereNull('tour_guide_paid_at')
            ->with(['journey', 'bookings'])
            ->chunkById(100, function (Collection $departures) use (&$total, &$ids): void {
                foreach ($departures as $departure) {
                    if ($departure->requiresGuideService()) {
                        $total = Egp::add($total, $departure->agreedOperationalFeesEgp()['guide']);
                        $ids[] = (int) $departure->id;
                    }
                }
            });

        return $this->guides = ['amount' => $total, 'ids' => $ids];
    }

    public function driverBalances(Driver $driver): DriverBalances
    {
        Gate::forUser(auth('admin')->user())->authorize('viewAny', DriverMonthlyStatement::class);
        Gate::forUser(auth('admin')->user())->authorize('view', $driver);

        return $this->drivers[$driver->id] ??= app(DriverLedger::class)->balances($driver);
    }

    private function authorizeJourneyFinancials(): void
    {
        abort_unless(auth('admin')->user()?->holdsPermission('journey_bookings.view_financials'), 403);
    }
}
