# TheVTravel — Journey Domain Stabilization
## Final Engineering Report

> **Corrected on 2026-12-07.** The acceptance review that followed this
> report rejected the duplicated expense workflow, the mandatory guide, the
> vehicle-only reading of the transportation budget and the retention of two
> duplicated legacy structures. `FINAL_CORRECTION_REPORT.md` is the current
> account; where the two differ, it is right. The sections superseded are
> §10 (actual expenses), §22 (legacy structures), §17 (test counts) and §26
> (assessment).

Date: 2026-12-06 · Laravel 13.39.0 · PHP 8.4.27 · Filament 5.11.0 · PHPUnit 13.4.5 · MySQL

---

### 1. Scope delivered

Batches 2R, 3, 4 and 5 were implemented in full on top of the valid work from
Batches 0, 1 and 2. Nothing was reduced in scope. The previously implemented
assumptions the owner has since rejected were corrected rather than preserved:
separate vehicle and driver costs, percentage driver compensation, mandatory
crew at confirmation, single-payment collections and four fixed expense
columns are all gone.

### 2. The business decisions this implements

One combined EGP transportation fee covering vehicle **and** driver. Fixed
amounts only. A single EGP guide fee, paid in full or not at all. Customer
revenue in USD, provider agreements in EGP, **no arithmetic between them**.
Confirmation needs a price and nothing operational. One atomic action closes a
departure and the bookings that travelled on it. Many partial customer
payments, with the recipient recorded explicitly. Dynamic itemised actual
expenses with a three-state knowledge model. A frozen estimate snapshot. The
full set is written out in `BUSINESS_RULES.md` beside this file.

### 3. Schema changes

Three migrations, all reviewable and all guarded:

- `2026_12_06_110000_correct_journey_operational_financial_model` — renames
  six columns so each says its currency, drops `currency` and
  `actual_vehicle_cost_egp`, adds five transportation-fee payment columns,
  and turns customer collections into a series.
- `2026_12_06_110100_create_journey_departure_expenses_table` — itemised
  actuals; drops the three fixed actual-cost columns.
- `2026_12_06_110200_add_estimate_snapshot_to_journey_departures` — the
  frozen itemised budget and the moment it was frozen.

Renames are in-place and data-preserving. The per-booking unique index on
collections was replaced with a plain index (added **before** the unique was
dropped, because MySQL refuses to drop an index a foreign key relies on), and
two foreign keys were named explicitly to stay inside MySQL's 64-character
identifier limit.

### 4. Data-loss refusal guards

Two guards refuse to proceed rather than discard money:

- A separate `actual_vehicle_cost_egp` on any departure refuses the whole
  migration, naming the row count, because there is no correct way to fold a
  separate vehicle figure into an agreement that was never made as one.
- Any value left in the three fixed actual-cost columns refuses, because a
  bucket called "extra" cannot be split into the named expenses it stood for.

Both were **exercised against real planted data** and both refused with the
schema and the figures untouched (§18).

### 5. The currency boundary

`Money` is USD with no conversion of any kind. `Egp` is EGP with a one-way
EGP→USD conversion at an explicit 4-decimal rate. `DriverBalances` carries a
third, never-netted obligation, `journeyTransportationPayableEgp`, and
`netSettlement()` is documented and tested as the USD position only.

### 6. The reporting rate

One rate per departure, copied from the configured setting the first time
anything is reported at it and immutable afterwards. Changing the global rate
to 60 or 70 moves no closed operation's figures — asserted directly.

### 7. Confirmation

`ConfirmJourneyBooking` requires a final price (falling back to the backend's
own quote) and nothing else. The departure, driver and guide prerequisites
were removed; the audit entry still records them when they exist and records
`null` honestly when they do not.

### 8. Completion

`CompleteJourneyDeparture` is the only entry point. In one transaction it
locks the departure, refuses an already-completed, cancelled, driverless,
fee-less or empty operation, refuses any travelling booking that is not yet
commercially confirmed (naming the booking, not a state machine), completes
every travelling booking, then freezes the driver, the earning, the reporting
rate and the itemised estimate. `CompleteJourneyBooking` has no public
standalone method and the Filament button for it was removed.

### 9. Customer collections

Many payments per booking. Status is derived. The recipient is explicit, with
**Company** as the default — the one answer that cannot fabricate an
obligation for somebody else. Company receipts create no driver debt and need
no driver at all, so a deposit can be taken before any van is arranged. Driver
receipts record the person who actually took the cash and survive a later
reassignment. Over-collection, zero and negative amounts are refused. An
`idempotency_key` unique index makes a double-submitted form one payment.

### 10. Actual expenses

One row per real expense, optionally linked to a budgeted item by a stable
opaque key, each carrying what is known: not established / incurred / not
incurred. An unresolved line keeps the realised cost **unknown** rather than
reporting a profit the operation has not made. There is deliberately no
vehicle or guide expense line — both are agreed fees on the departure, and a
second place to record them is how the same money gets subtracted twice.

### 11. The frozen estimate

Completion writes an itemised snapshot: rate, vehicle, passengers, bookings,
lines, totals, expected revenue and profit. Reconfiguring a journey or the
exchange rate afterwards moves nothing — asserted.

### 12. Settling the EGP obligations

`RecordTransportationFeePayment` settles the combined fee in full, is
available **after** completion without reopening the record, refuses a second
payment, a cancelled departure, a missing driver, a missing agreement and a
mismatched amount. The guide fee works the same way and remains full-payment
only.

### 13. Post-confirmation commercial adjustment (Batch 4)

A confirmed booking's price may be adjusted, with a required reason, an audit
entry marked `after_confirmation`, and a hard floor at the money already
collected. Completed and cancelled bookings are locked for good. This replaces
cancel-and-rebook, which destroyed a booking's history, departure assignment
and payments in order to change one figure.

### 14. Authorization

Two new permissions, `journey_departures.record_expenses` and
`journey_bookings.pay_driver`, registered in the seeder and enforced by
`JourneyDeparturePolicy`. Tested: a dispatcher sees neither button and is
refused by the policy; the two permissions grant independently.

### 15. Administrator interface

The departure page shows the EGP obligations, the itemised expenses, the
realised total, the reporting rate and a hint when the estimate is frozen.
New actions record an expense and pay the transportation fee; the old
four-box actual-costs modal and the standalone complete-booking button are
gone. The booking page shows a three-state collection badge, every payment as
its own line with its recipient, and a collection modal with amount,
recipient, driver, reference and a hidden idempotency key.

### 16. Localisation

Every new string exists in English and Arabic. The two files were compared key
by key: no key is missing from either (the only asymmetry is eight
pre-existing CMS keys unrelated to this work). Nine stale keys describing the
removed percentage-compensation model were deleted after confirming no code
reads them.

### 17. Test results

| Suite | Result |
| --- | --- |
| Full suite | **2 031 passed**, 13 089 assertions |
| `tests/Feature/Journeys` | 353 passed |
| `JourneyOperationalFinanceTest` (new, 12 tests) | 12 passed |
| Concurrency suite on `vtravel_financial_fixes_20261125` | 7 passed |

Two failures remain in the default full run and the suite is therefore **not**
described as green:

1. `Cms\Phase4FinalQaTest > fresh seed creates exactly…` — pre-existing, in
   the CMS domain, unrelated to this work and untouched by it.
2. `FinancialIntegrityConcurrencyTest` (7 tests) — the file refuses by design
   to run against anything but its dedicated disposable database. All seven
   pass when run against it, verified after the final code change.

### 18. Migration verification

On disposable databases only. `vtravel` was never migrated, written to or
reset; it was read once by `mysqldump --single-transaction` to make the copy.

| Check | Result |
| --- | --- |
| Fresh migrate from zero (`vtravel_verify_20261206_fresh`) | all applied |
| Copy of development migrated forward (`vtravel_verify_20261206_copy`) | applied once guards satisfied |
| Vehicle-cost guard, with planted data | **refused**; column, value, renames and new table all untouched |
| Fixed-actuals guard, with planted data | **refused**; nothing changed |
| Rename fidelity | 9 400.00 / 600.00 / 50.0000 preserved by value |
| Rollback 3 steps | clean; old names and values restored |
| Reapply | clean |

`down()` restores schema, not the data in dropped columns. This is stated in
the migrations and is not a recovery path.

### 19. Concurrency

Row locks with re-reads inside the transaction, a unique idempotency index,
and `DriverPeriodLock`. Verified by the seven-test suite: two operators
completing the same departure produce one earning; two first expense
recordings produce one reporting rate; concurrent reassignment, assignment,
and statement closure versus backdated posting all serialize.

### 20. Queries and indexes

`journey_customer_collections`: plain index on the booking (so a booking can
have many payments), unique on `idempotency_key`, composite
`(driver_id, collected_at)` for the ledger. `journey_departure_expenses`:
unique `(departure, item_key)` — NULL keys stay distinct, which is intended
for unplanned expenses — plus `(departure, status)`. The booking list and the
departure page eager-load the new relations.

### 21. Audit trail

Every money-moving action logs its own entry with the position after the act,
not only the movement: collections log `collected_total` and
`outstanding_after`; completion logs the frozen earning, the rate, the
bookings closed, the frozen estimate total and — explicitly — that nobody was
paid; price adjustments log the status at the time and whether they were post-
confirmation.

### 22. Obsolete code reviewed and deliberately kept

`journeys.expense_components`, `journeys.base_adult_price`,
`journey_bookings.traveler_count` and `journey_bookings.vehicle_category` were
each investigated and **all four were kept at the time**, on the ground that
live code still read them. The acceptance review rightly rejected that
reasoning for two of them: code reading a duplicate is not a reason to keep
two sources of one truth. `journeys.expense_components` and
`journey_bookings.traveler_count` were removed on 2026-12-07 under a guard;
`base_adult_price` and `vehicle_category` are kept as historical record. See
`FINAL_CORRECTION_REPORT.md` §11.

### 23. What was not verified

No verification was performed in a real browser: the application requires an
administrator sign-in whose credentials were not available in this session.
The administrator interface was verified instead through Filament/Livewire
component tests that mount the real pages and call the real actions. Nothing
was deployed, committed or pushed. Production was never touched.

### 24. Residual risks

- **Deployment data**: production may hold values in the columns the
  migrations drop. The guards will refuse there exactly as they refused here,
  which is the intended behaviour and means the release needs a data
  remediation step before the migration, not after.
- **Historical collections** backfill as driver receipts (the column default),
  which is right for every row that existed, since only drivers could collect
  before. Any office receipt recorded before this change is mislabelled and
  cannot be distinguished retrospectively.
- **The CMS seeder failure** is unrelated but still red, so the suite cannot
  be used as a single pass/fail gate until it is fixed.

### 25. Recommended release procedure

1. On a copy of production, run the migration and read whatever the guards
   refuse. Re-enter those figures as agreed transportation fees and itemised
   expenses, deliberately, with the owner.
2. Re-run on the copy until it applies cleanly; keep the remediation as a
   written script.
3. Take a full backup. Apply during a quiet window; the DDL is not
   transactional and `down()` is not data recovery.
4. After the release, spot-check one completed departure's frozen estimate and
   one driver's three balances.

### 26. Assessment

**CONDITIONAL GO.**

The domain work is complete and verified: 2 031 tests pass, the concurrency
suite passes on its own database, the migrations apply forward and backward on
a real copy of development, and both data-loss guards were proven to refuse
with real data planted in front of them.

The conditions are the three in §25 step 1–2 and the CMS failure in §17:

1. Production data must be inspected with the guards and remediated with the
   owner **before** the migration is run there. The guards make this safe to
   attempt, but they will stop the release if it is skipped.
2. The pre-existing `Cms\Phase4FinalQaTest` failure should be fixed or
   formally accepted, so the suite can act as a release gate.

Neither condition is a defect in this work. Nothing outstanding blocks the
Journey domain itself.
