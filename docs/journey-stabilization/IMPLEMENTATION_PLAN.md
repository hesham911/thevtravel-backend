# Journey Domain — Implementation Plan

## Batch 0 — Audit (complete)

Read the real schema and the real actions rather than trusting any summary.

## Batch 1 — Ownership (complete)

Move the driver, the guide and their fees from the booking to the departure,
so one morning's work carries one obligation however many parties travel.
Authorized private→shared sharing. Orphaned columns dropped under a guard.

## Batch 2 — Commercial configuration (complete)

Generic, configuration-driven expenses with stable opaque keys. Quote
signature canonicalisation. Historical booking snapshots.

## Batch 2R — Correcting rejected assumptions (complete)

The owner's settled decisions superseded what Batch 2 had implemented.

1. `2026_12_06_110000_correct_journey_operational_financial_model`
   Renames every fee column to say EGP, drops `currency` and
   `actual_vehicle_cost_egp` (guarded), adds the transportation-fee payment
   columns, turns collections into a series (plain index + `received_by` +
   `payment_reference` + `idempotency_key`, nullable driver).
2. `2026_12_06_110100_create_journey_departure_expenses_table`
   Itemised actuals; drops the three fixed actual columns (guarded).
3. `2026_12_06_110200_add_estimate_snapshot_to_journey_departures`
   The frozen itemised estimate.

Domain layer: three new enums, one new model, three new actions, two rewritten
actions, a rewritten economics DTO and costing service, a third EGP balance
on `DriverBalances`, new permissions and policies, Filament and both locales.

## Batch 3 — Collections and completion (complete)

Partial payments, company vs driver custody, idempotency, and the single
atomic completion that freezes the earning and the budget together.

## Batch 4 — Controlled commercial paths (complete)

Post-confirmation price adjustment with a reason and a floor at money
collected. Operational readiness enforced at completion (driver, agreed fee,
confirmed bookings, non-empty). Authorization coverage for the two new
finance permissions. Standalone and merged both verified end to end.

## Batch 5 — Verification (complete)

Full regression, the concurrency suite on its dedicated disposable database,
migration verification on disposable copies including the refusal guards and
a rollback/reapply round trip, index review, obsolete-code review.

## Batch 6 — Final core stabilization corrections (complete)

The acceptance review rejected four things this batch corrects. None of them
was a missing feature; each was one real-world amount with more than one place
to put it, or one assumption that is not true of every journey.

1. **One place to enter what a day cost.** `JourneyDepartureReconciliation`
   presents the estimated and the actual side of every applicable expense as
   one list. The three authoritative records are unchanged — the agreed
   transportation fee, the agreed guide fee, one expense row per item — but
   the expense form no longer offers, and `RecordDepartureExpense` now
   refuses, an item that is settled as an agreed fee. Nothing is entered
   twice and nothing is counted twice.
2. **The conditional guide.** `journeys.guide_service_item_key` names which
   of a journey's own configured expense rows is the guide's service, or
   nothing. Mandatory list → every departure owes it; booking-options list →
   only a departure somebody chose it on; absent → no guide, no fee, no
   obstacle to completing. By key, never by name.
3. **Readiness before the morning.** `JourneyDepartureReadiness` derives the
   operational gaps whenever asked, with no new status and without touching
   the financial reconciliation.
4. **Integrity corrections.** A currency-reinterpretation guard on
   `2026_12_06_110000`, RESTRICT on `completed_driver_id` and `tour_guide_id`,
   and the legacy-structure consolidation that removes
   `journeys.expense_components` and `journey_bookings.traveler_count`.

Three migrations: `2026_12_07_100000_add_guide_service_to_journeys_table`,
`2026_12_07_100100_protect_historical_journey_earnings_from_deletion`,
`2026_12_07_100200_consolidate_legacy_journey_structures`.

Results and the full account are in `FINAL_CORRECTION_REPORT.md`.
