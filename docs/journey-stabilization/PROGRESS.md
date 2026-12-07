# Journey Domain — Progress

Last updated: 2026-12-07

## State

| Batch | State |
| --- | --- |
| 0 — Audit | complete |
| 1 — Ownership | complete |
| 2 — Commercial configuration | complete |
| 2R — Correcting rejected assumptions | complete |
| 3 — Collections and completion | complete |
| 4 — Controlled commercial paths | complete |
| 5 — Verification | complete |
| 6 — Final core corrections | complete |

## Test results (2026-12-07)

| Suite | Result |
| --- | --- |
| Full suite (`php artisan test`) | **2 055 passed, 8 failed, 0 skipped**, 13 186 assertions |
| `tests/Feature/Journeys` | 395 passed, 2 755 assertions |
| `JourneyUnifiedExpenseTest` (new) | 24 passed |
| Concurrency suite, on `vtravel_financial_fixes_20261125` | 7 passed, 35 assertions |

The 8 failing **test cases** in the default full run have two causes, neither
of them this work:

1. `FinancialIntegrityConcurrencyTest` — **7 of the 8 cases**. The file
   refuses by design to run against any database but its own disposable one.
   All seven pass when run against it, which is the row above.
2. `Cms\Phase4FinalQaTest > fresh seed creates exactly the defined pages and
   sections` — **1 case**. Pre-existing CMS drift: the seeded set now includes
   a `transfers` page that the test's hard-coded list omits. Outside this
   domain and deliberately not corrected here.

The suite is therefore **not** described as green: the CMS failure is real
and is simply not ours.

## Migration verification (2026-12-06)

Performed only on disposable databases. The development database `vtravel`
was never migrated, written to or reset; it was read once, by `mysqldump
--single-transaction`, to produce the copy.

| Check | Database | Result |
| --- | --- | --- |
| Fresh migrate from zero | `vtravel_verify_20261206_fresh` | all migrations applied |
| Copy of development, migrated forward | `vtravel_verify_20261206_copy` | applied after guards satisfied |
| Refusal: separate vehicle cost present | copy | **refused**, schema and data untouched |
| Refusal: fixed actual columns occupied | copy | **refused**, schema and data untouched |
| Renames preserve values | copy | every figure survived, by value |
| Rollback 3 steps, then reapply | copy | both directions clean |

`down()` restores the **schema**, not the data in the columns the migrations
drop (`actual_vehicle_cost_egp`, `currency`, the three fixed actual columns).
This is stated in the migrations themselves and is not data recovery.

## Legacy structures — final adjudication (2026-12-07)

| Structure | Verdict |
| --- | --- |
| `journeys.expense_components` | **removed**; a second list of the same mandatory expenses, consolidated into `operating_cost_items` under a guard |
| `journey_bookings.traveler_count` | **removed**; a stored `adults_count + children_count` |
| `journeys.base_adult_price` | **kept** as historical: the owner's own catalogue figure, which the importer and the seeders preserve and the admin form shows read-only |
| `journey_bookings.vehicle_category` | **kept** as historical: the vehicle the quotation assumed, which a departure may legitimately differ from |

This supersedes the earlier entry that kept all four: the first two were kept
then only because code still read them, which is not a reason to keep two
sources of one truth.

## Migration verification (2026-12-07)

On the newly created disposable database `vtravel_core_accept_20261207` only.

| Check | Result |
| --- | --- |
| `migrate:fresh` from zero | clean |
| Rollback of the last 6 migrations | clean; legacy column names restored |
| Currency-reinterpretation guard, non-EGP row planted | **refused**, naming `agreed_driver_fee_amount -> agreed_transportation_fee_egp: 1 row(s) (GUARD-0001)`; value, legacy names and `jcc_booking_unique` all intact, new names absent |
| Same row marked `EGP` | migrated; `200.00` carried into `agreed_transportation_fee_egp` |
| Consolidation guard, unkeyed legacy component planted | **refused**; data intact, column still present |
| Keyed legacy component | consolidated to `item_permits, item_legacy`; `expense_components` and `traveler_count` both gone |
| `migrate:fresh --seed` | completed (CMS, official journeys, Luxor day trip, pricing settings, transfers page) |

## Outstanding verification requirements (still open at this checkpoint)

None of these is complete, and none may be presented as complete.

| # | Requirement | State |
| --- | --- | --- |
| 1 | **Browser verification** of the departure reconciliation list, the expense form's refusal of an agreed obligation, the readiness panel and the three guide configurations, with real administrator credentials | **not performed** — no browser verification of any kind took place and no administrator credentials were available. The admin interface was verified only through Filament/Livewire component tests. Staging prerequisite. |
| 2 | `Cms\Phase4FinalQaTest > fresh seed creates exactly the defined pages and sections` | **still failing**, pre-existing and unrelated; deliberately not corrected. Until it is fixed or formally accepted the full suite cannot act as a single release gate. |
| 3 | Release preflight (`FINAL_CORRECTION_REPORT.md` §9) against a copy of **staging** | not run |
| 4 | Release preflight against a copy of **production**, with any guard refusal re-entered deliberately with the owner | not run — production was never accessed and no production credentials were requested |
| 5 | One full lifecycle exercised by hand on staging: configure → quote → confirm → collect partially → assign → reconcile → complete → settle | not performed |
| 6 | `2026_12_06_100300_drop_orphaned_departure_sharing_columns` against the development database | **not executed**, and must not be without explicit authorization |
| 7 | Post-release spot checks: one completed departure's frozen estimate, one reconciliation list, one driver's three balances | not performed |

This work exists only as a local checkpoint on the branch
`journey-core-stabilization`. It has not been pushed, merged or deployed, and
no migration has been run against any database but the disposable ones named
above.
