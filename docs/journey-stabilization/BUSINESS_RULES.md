# Journey Domain — Business Rules

The rules below are the owner's settled decisions. Where a rule contradicts
code that existed before, the rule wins and the code was changed.

## 1. Two currencies, two agreements

| What | Currency | Why |
| --- | --- | --- |
| Customer price, deposits, balances | **USD** | The customer agreement is made in dollars. |
| Transportation fee (vehicle **and** driver, combined) | **EGP** | Agreed with the driver in Egypt, in pounds. |
| Guide fee | **EGP** | Same. |
| Actual operational expenses | **EGP** | Paid locally in pounds. |

There is **no arithmetic between the two currencies**. Pounds are never added
to dollars, and no obligation in one is ever netted against an obligation in
the other. The company settles them as two separate acts: the driver hands
over the customers' dollars, and the company pays the driver pounds.

A single EGP→USD rate exists for **reporting only**. It is copied onto the
departure the first time anything is reported at it and is immutable
thereafter, so a later configuration change cannot rewrite a closed month's
margin. The original amount and its currency remain authoritative.

## 2. One combined transportation fee

The vehicle and the day's driving are **one fixed EGP amount per departure**.
There is no separate vehicle expense and no separate driver wage. A second
place to record the van is how the same money gets subtracted twice.

The **estimated** side is the same service. A journey's configured vehicle
cost — `private_vehicle_cost_egp`, `microbus_cost_egp`, `minibus_cost_egp` —
is the budget for the vehicle **and its driver** together, not a van rental
with a wage still to add. 9 000 EGP budgeted against 8 500 EGP agreed is a
saving of 500, and anything that read the budget as vehicle-only would report
a cost overrun on a morning that came in cheap. The administrative label, the
reconciliation and the variance all say so.

The fee belongs to the departure and is counted once, whatever the revenue,
the number of bookings or any discount given to a customer.

**Fixed amounts only.** There is no percentage-based driver compensation
anywhere in the Journey domain. (The separate Transportation module keeps its
percentage commissions; they are a different business and are untouched.)

## 3. The guide fee, where a guide applies

One fixed EGP lump sum per departure, **paid in full or not at all**. Partial
guide payments are forbidden. Payment is available after operational
completion and does not reopen the completed record.

**A guide is not a fact about every journey.** Three cases, all supported:

| The journey | What follows |
| --- | --- |
| runs with a driver alone | no assignment, no fee, no obligation, no zero record, and completion is not blocked |
| includes a guide in its price | every departure owes one guide fee |
| offers a guide as an extra | only the departures a customer chose it on owe one |

Which case a journey is, is one explicit field: `journeys.guide_service_item_key`
names one of that journey's own configured expense rows by the opaque key the
configuration already assigns. Blank means no guide. Whether the named row is
in the mandatory list or the booking options is what decides between the
second and third cases, so the decision is never restated.

The association is **never** a name, a translated label, a journey slug or a
record id. An expense called "Tour guide" in English is called something else
in Arabic and may be renamed tomorrow.

## 4. Confirmation is commercial only

Confirming a booking needs **a price, and nothing else**. It does not require
a departure, a driver or a guide.

Four independent things, confirmed independently:

| | |
| --- | --- |
| Commercial confirmation | the customer agreement |
| Operational planning | a departure the booking joins |
| Resource assignment | a driver and a guide, with their fees |
| Execution readiness | derived and visible **before** the departure runs |

A customer books in December for March; the office confirms that day and
arranges the van nearer the time. Requiring the crew up front left an
administrator two choices — refuse a paying customer, or invent a placeholder
driver and an artificial departure — and both are worse than the thing the
check was guarding against.

## 5. Completion is one atomic action

**One** action completes the departure and every booking that received the
service, in one transaction. A cancelled booking stays cancelled: it did not
travel. Every travelling booking must already be commercially confirmed.

Completion requires a driver and an agreed transportation fee, and at least
one travelling booking. It does **not** require anybody to have been paid or
to have paid: an operation that ran is an operational fact, and refusing to
record it until the books balance would mean refusing to record what happened.

Completion freezes, once and never recomputed:

- who actually drove (`completed_driver_id`)
- the combined transportation fee as it stood (`transportation_fee_earned_egp`)
- the reporting rate, if nothing had fixed it yet
- the itemised estimate the result will be measured against
- when the work was done

## 6. Customer money

A booking has **many** payments. A family pays a deposit when they book and
the balance on the morning, sometimes to the office and sometimes in cash to
the driver. Each payment is its own record with its own date, recipient and
reference. Paid / part paid / unpaid is **derived** from the payments, never
stored.

Who received the money is asked explicitly and never inferred:

- **Company**: creates **no driver debt at all**.
- **Driver**: cash the company is owed back, recorded against the driver who
  actually took it. Reassigning the departure afterwards cannot move it.

A payment may not exceed the outstanding balance, and may not be zero or
negative. The same submitted form twice records one payment.

## 7. One place to enter what a day cost

There are exactly **two** expense contexts in this business:

| Context | Where it lives |
| --- | --- |
| What a journey is **budgeted** to cost | the journey's own configuration, entered once |
| What one **departure** really cost | that departure, entered once |

Every actual amount has **exactly one** authoritative record, is entered once
and counted once:

| Cost | Its one record |
| --- | --- |
| Transportation (vehicle **and** driver) | `journey_departures.agreed_transportation_fee_egp`, agreed when the driver is assigned |
| The guide's service, where one applies | `journey_departures.agreed_guide_fee_egp`, agreed when the guide is assigned |
| Every other expense | one `journey_departure_expenses` row per budgeted item |
| An unplanned expense | a `journey_departure_expenses` row with no item key |

The administrator sees **one list**, assembled from the journey's budget and
the bookings on board, each line naming the record that owns its amount. No
amount is enterable in two places: the expense form refuses an item that is
settled as an agreed obligation, and does not offer one. A provider payment
settles an obligation and never records a second cost.

Nothing in that list is optional to answer. Every applicable expense appears
whether or not anybody has touched it; a per-departure expense shared by the
whole van appears **once**; an expense nobody entered is a line in the state
*not entered*, not an absence. While anything is unanswered the departure's
actual cost is reported as **incomplete** rather than as a figure that
quietly excludes whatever nobody remembered.

## 7a. Actual expenses are itemised and dynamic

Four fixed columns (vehicle, permits, meals, "extra") could not express an
operation with five real expenses, so the actual cost could never be compared
with the budget it existed to test. Expenses are now rows, each optionally
linked to a budgeted item by a stable opaque key.

Each expense says **what is known**:

| State | Meaning |
| --- | --- |
| Not entered | nobody has opened a line for it. An oversight, and the realised cost stays **unknown**. |
| Not established yet | a line is open and the amount is not known. A known open question, also unknown. |
| Incurred | a known amount. |
| Confirmed: cost nothing | a real `0.00` — the service was used and was free. An answer. |
| Confirmed: not incurred | it never happened. Also an answer. |

**Unknown is never substituted with zero.** A zero reads as good news and
nobody questions it.

## 8. Money adjustments after confirmation

A confirmed booking's price may be adjusted — prices do change — but never
silently. Every adjustment carries a reason, names its author, enters the
audit trail marked as post-confirmation, and may **not** fall below what the
customer has already paid (that would leave a refund obligation nothing will
pay). A completed or cancelled booking is locked for good.

## 9. Authorization

Recording what a day cost and recording that a driver was paid are finance
work, each with its own permission (`journey_departures.record_expenses`,
`journey_bookings.pay_driver`). A dispatcher who can plan a departure cannot
assert that money left the company.

## 9a. Planning and readiness

A journey may run **more than one departure on the same date** — two vans to
Luxor on one morning is an ordinary Tuesday — so there is no unique
constraint on journey and date.

Readiness is **derived**, never a status: somebody to drive it, a vehicle that
seats the party, a journey that prices that vehicle, confirmed bookings on
board, and an agreed fee with each provider the departure actually owes one
to. It is answerable from the moment the departure exists.

Readiness and financial reconciliation are **separate questions**. An expense
nobody can know yet — the permits bought on the morning — must not hold up
preparing a departure, and stays unresolved in the reconciliation until
somebody finds out.

## 9b. Vehicles and party sizes

Two separate facts, never conflated:

| | |
| --- | --- |
| Private booking | 1–3 travellers |
| Group booking | minimum 4 |
| Private car | 1–3 |
| Microbus | up to **8** |
| Minibus | 9–16 |

Children count towards capacity, infants included: they occupy a seat. A
party of **eight is a microbus** — two group bookings of four share one.

Child pricing is policy, not a second stored price: 13+ pays the adult fare,
5–12 pays half, under 5 is free, identically for Private and Group.

## 10. Explicitly out of scope

Selection groups, expense classification, a commercial requirements engine,
an activity engine, `required_for_publication` flags, rule engines, percentage
journey driver compensation, separate actual vehicle and driver expenses,
automatic cross-currency offsets, a currency settlement engine, supplier
management, general accounting infrastructure, new payment gateways, partial
guide payments, dashboard usability redesign, expense classification taxonomies,
guide detection by name or label, no-show charges, refund and cancellation
policies, automatic currency conversion of historical agreements.
