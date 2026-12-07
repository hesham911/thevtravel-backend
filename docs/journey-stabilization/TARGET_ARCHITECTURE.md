# Journey Domain — Target Architecture

## Three models, three jobs

| Model | Owns |
| --- | --- |
| `Journey` | the commercial definition: the product, its prices, its budgeted expenses |
| `JourneyBooking` | one customer's agreement: party, date, agreed price, their payments |
| `JourneyDeparture` | one operation: the van, the crew, their EGP fees, what it really cost |

A departure is canonical for **both** a single private booking and a merged
group. There is no second code path for "standalone", which is what used to
let a driver be paid once per booking instead of once per morning.

## The currency boundary

Two value objects, and they do not meet:

- `App\Support\Transportation\Money` — USD. BCMath decimal strings, no
  conversion of any kind.
- `App\Support\Pricing\Egp` — EGP. One-way EGP→USD conversion at an explicit
  rate, 4-decimal rate scale, refuses negative amounts.

Every monetary column says its currency in its name (`..._egp`, `..._usd`,
or USD by the domain's convention for customer money). In a two-currency
domain that is the only way a figure can be read safely.

`DriverBalances` carries **three** obligations:

| | Currency | Direction |
| --- | --- | --- |
| `companyReceivable` | USD | the driver holds the company's cash |
| `driverPayable` | USD | transfer commission the company owes |
| `journeyTransportationPayableEgp` | EGP | journey fees the company owes |

`netSettlement()` is the **USD position only**. The pounds are reported
beside it. Netting them would invent an exchange nobody agreed.

## One expense list, three authoritative records

`JourneyDepartureReconciliation` assembles one departure's expenses as a
single list, estimated beside actual. It is the only thing that answers
"what did this morning cost, and is that figure finished?".

The three internal sources stay as they are, because each is right; what
changed is that nothing is entered or counted twice.

| Source | The one record | Entered |
| --- | --- | --- |
| transportation | `agreed_transportation_fee_egp` (vehicle **and** driver) | with the driver's assignment |
| guide | `agreed_guide_fee_egp`, only where a guide applies | with the guide's assignment |
| expense | one `journey_departure_expenses` row per budgeted item | in the departure's expense form |

Line assembly:

- the estimated side is the **frozen snapshot** for a completed departure and
  the live budget for one being planned, so a historical reconciliation
  cannot be rewritten by a configuration change;
- the budget's per-booking repetitions are folded to **one line per stable
  key**, and a per-departure line is already counted once;
- a budgeted expense with no record is a line in the state `missing`;
- a recorded expense whose configured item has since been deleted still
  appears, because the money was still spent;
- `RecordDepartureExpense` **refuses** an item key that is settled as an
  agreed obligation, and `enterableItemOptions()` does not offer one.

`JourneyDepartureReadiness` answers the separate question of whether the
departure can physically run. It is derived every time it is asked — there is
no readiness status — and it deliberately ignores unknown expenses.

`journeys.guide_service_item_key` is the whole of the conditional-guide
mechanism: one nullable stable key naming the configured expense row the
guide's service is sold as, resolved by `JourneyExtras::guideServiceItem()`,
with the list that row is in deciding mandatory versus optional. No flag on
every expense, no classification, no name matching.

## Actions

| Action | Responsibility |
| --- | --- |
| `ConfirmJourneyBooking` | the commercial agreement. Needs a price. |
| `OverrideJourneyBookingPrice` | a recorded price adjustment, with a floor at money collected. |
| `AssignBookingToDeparture` | operational planning, incl. authorized private→shared. |
| `AssignJourneyDriver` / `AssignTourGuide` | resource assignment with EGP fees. |
| `CompleteJourneyDeparture` | **the one** completion: departure + its bookings, atomic. |
| `CompleteJourneyBooking::asPartOf()` | the per-booking step. No public standalone entry point. |
| `RecordJourneyCustomerCollection` | one customer payment, with an explicit recipient. |
| `RecordDepartureExpense` | one itemised actual expense; establishes the reporting rate once; refuses an agreed obligation. |
| `RecordTransportationFeePayment` | settles the combined EGP fee, after completion. |
| `RecordTourGuidePayment` | settles the EGP guide fee, in full. |

Every action authorizes, locks the row it is about to act on
(`refreshForUpdate()`), re-checks state inside the transaction, and writes
the activity trail itself.

## Immutability and snapshots

Two distinct financial events, never merged:

1. **The booking quotation snapshot** — what the customer was quoted, frozen
   at booking. Canonicalised quote signature.
2. **The departure estimate snapshot** — the itemised budget, frozen no later
   than completion. Without it, editing a journey's costs silently rewrote
   what every past operation was expected to cost.

The reporting rate is a third: one per departure, copied not read live.

## Concurrency

Row locks plus re-reads inside the transaction, an `idempotency_key` unique
index on collections, and `DriverPeriodLock` for closed settlement periods.
Two administrators pressing the same button produce one earning, one payment,
one collection.

## Storage

| Table | Shape |
| --- | --- |
| `journey_departures` | the operation; EGP fee columns, payment columns, `estimate_snapshot`, `reporting_egp_per_usd` |
| `journey_departure_expenses` | itemised actuals; unique on (departure, item_key), index on (departure, status) |
| `journey_customer_collections` | a series per booking; plain index on booking, unique on `idempotency_key`, composite (driver, collected_at) |
| `journeys.guide_service_item_key` | nullable stable key: which configured expense is the guide's service, or none |

Deleted as duplicated or derivable: `journeys.expense_components` (a second
list of mandatory expenses, consolidated into `operating_cost_items`) and
`journey_bookings.traveler_count` (a stored `adults_count + children_count`).
`journey_departures.completed_driver_id` and `tour_guide_id` now RESTRICT on
delete, so a hard deletion cannot orphan a frozen earning.

## What was deliberately not built

No rule engine, no classification system, no currency settlement engine, no
percentage compensation, no supplier module. The business workflow is simple
and the software is kept the same size as the business.
