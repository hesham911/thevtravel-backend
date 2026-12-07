# TheVTravel — Final Core Stabilization Correction Report

Date: 2026-12-07 · Laravel 13.39.0 · PHP 8.4.27 · Filament 5.11.0 ·
PHPUnit 13.4.5 · MySQL

This report covers only the corrections required by the acceptance review. The
work it corrects is described in `FINAL_REPORT.md`, whose §10, §17, §22 and
§26 this report supersedes.

---

## 1. Root cause of each rejected issue

| Issue | Verified root cause |
| --- | --- |
| The same cost entered twice | Three authoritative records existed — the agreed transportation fee, the agreed guide fee, one expense row per item — and each was correct, but the expense form offered **every** budgeted item including the two that are settled as agreed fees. Nothing forbade a second entry, so the administrator could enter one morning's driver fee at assignment and again as an expense, and the second one was added to the cost. |
| The estimated list had to be retyped | The departure page listed only the expense rows somebody had already created. A budgeted expense with no row was invisible, so the only way to see the list was to recreate it by hand, item by item, including typing zeros for what had not been spent. |
| An unentered expense vanished | `actualExpensesEgp()` summed what existed. Nothing compared it to the budget, so an expense nobody entered reduced the apparent cost and inflated the profit, silently. |
| The guide was mandatory | `hasUnagreedFees()` and the obligation total required `agreed_guide_fee_egp` on every departure. A journey that runs with a driver alone could never be financially complete, and the only way to close one was a fake zero guide fee. |
| A duplicate guide entry path | The guide's fee was an agreed obligation **and** a selectable expense item, for the same reason as the transportation fee. |
| The transportation budget read as vehicle-only | A documentation and labelling defect, not a code defect: the stored figure has always been the combined vehicle-and-driver service. Several comments, two admin labels and one worked example in the earlier report described it as a vehicle cost. |
| A rename reinterpreted currency | `2026_12_06_110000` renamed `agreed_driver_fee_amount` to `agreed_transportation_fee_egp` and dropped the `currency` column in the same migration. With no legacy rows that is a correct structural change; with a row holding 200 USD it would have silently become 200 EGP. |
| A deleted driver could orphan an earning | `completed_driver_id` and `tour_guide_id` were `nullOnDelete()`. A hard delete would leave a frozen earning with nobody attached to it. |
| Two duplicated legacy structures | `journeys.expense_components` was a second list of the same mandatory expenses; `journey_bookings.traveler_count` was a stored `adults_count + children_count`. Both were kept earlier only because code read them. |

## 2. The final expense-entry design

Two contexts exist and no more:

| Context | Where | What it holds |
| --- | --- | --- |
| Estimated | the journey's pricing configuration | the combined transportation budget per vehicle, and every configured expense row with its basis |
| Actual | the departure | what the day really cost |

Inside the actual context the departure page shows **one list**, assembled by
`app/Services/Journeys/JourneyDepartureReconciliation.php`: every applicable
expense, estimated beside actual, with its variance and its state. The
administrator never recreates the list and never types a zero to mean "not
spent" — the line is already there, and answering it is a choice of state.

The three authoritative records are unchanged, because each is the right place
for its amount. What changed is that each amount now has exactly one entry
point:

- `RecordDepartureExpense` **refuses** an `item_key` that is settled as an
  agreed obligation, with a named error rather than a warning;
- `enterableItemOptions()` does not offer those items at all, so the refusal
  is a backstop and not the user experience;
- `AssignTourGuide` refuses a departure whose journey has no guide service;
- the provider payment actions (`RecordTransportationFeePayment`, the guide
  payment) settle an existing obligation and create no expense row —
  asserted directly: paying the provider leaves `actualCostEgp()` identical.

Unplanned expenses are entered in the same form with no item, and appear in
the same list as lines with no estimate. There is no parallel system.

## 3. Source of truth for every monetary amount

| Amount | The one record | Currency | Entered |
| --- | --- | --- | --- |
| Customer price | `journey_bookings.final_price_usd` + the quotation snapshot | USD | quotation / confirmation / authorized adjustment |
| Customer money received | one `journey_customer_collections` row per payment | USD | collection action |
| Estimated transportation (vehicle **and** driver) | `journeys.{car,microbus,minibus}_cost_egp` | EGP | pricing configuration |
| Estimated expense | one row in `journeys.operating_cost_items` / `booking_options` | EGP | pricing configuration |
| Actual transportation agreement | `journey_departures.agreed_transportation_fee_egp` | EGP | driver assignment |
| Actual guide agreement | `journey_departures.agreed_guide_fee_egp` | EGP | guide assignment |
| Actual expense | one `journey_departure_expenses` row | EGP | departure expense form |
| Transportation earned | `journey_departures.transportation_fee_earned_egp` | EGP | frozen by completion, once |
| Provider settlement | the payment columns on the departure | EGP | payment action |
| Reporting rate | `journey_departures.reporting_egp_per_usd` | rate | copied once, immutable |

Changing an authoritative amount requires updating nothing else. USD and EGP
are never added together; EGP is converted one way, at the departure's own
frozen rate, only to express a profit figure.

## 4. Conditional guide behaviour

One nullable column, `journeys.guide_service_item_key`, names which of the
journey's **own configured expense rows** is the guide's service. The list
that row sits in decides whether the service is required or optional. There is
no name matching, no label matching, no slug and no record id.

| Configuration | Behaviour |
| --- | --- |
| key is null | No guide. No assignment (the action refuses), no fee, no obligation, no zero record, and completion is not blocked. |
| key names a row in `operating_cost_items` | Every departure owes one guide fee, counted once however many bookings travel. |
| key names a row in `booking_options` | The fee is owed only on a departure where at least one travelling booking's snapshot selected that key. |

`JourneyDeparture::requiresGuideService()` is the single predicate; the
economics DTO, the obligation total, `completeness()`, the readiness check and
the Filament button all read it. A journey with no guide reaches a complete
actual profit with no guide line anywhere.

Proven by `the_guide_service_is_identified_by_its_key_and_not_by_any_name`, which
renames the configured row to "Day leader" (and an Arabic label) and adds a
decoy row called "Guide boat hire" keyed `item_guide_boat`: the behaviour is
unchanged.

## 5. Reconciliation behaviour

- The estimated side is the **frozen snapshot** for a completed departure and
  the live budget otherwise, so a configuration change cannot rewrite history.
- Per-booking repetitions of one item fold into **one line per stable key**;
  a per-departure expense is shown and charged once.
- Identities are the stable opaque keys (`item_<random>`); renaming a row or
  reordering the list changes nothing.
- A budgeted expense with no record is a line in state `missing` — it does not
  disappear.
- A recorded expense whose configured item was later deleted still appears,
  because the money was still spent.
- Four distinguishable answers: **missing** (nobody has said), **incurred**
  (a known amount), **confirmed zero** (an amount of zero, deliberately), and
  **not incurred** (explicitly did not happen). `pending` marks a line opened
  but left unestablished.
- While anything is unresolved, `actualExpensesEgp` is null, the actual cost
  and actual profit are null, `completeness()` reports `unresolved_expenses`,
  the departure page shows an "actuals incomplete" warning, and the warning
  **names the outstanding expenses** so somebody can close them.

## 6. Estimated transportation semantics

The configured `car_cost_egp` / `microbus_cost_egp` / `minibus_cost_egp`
figures are the budget for the **combined vehicle-and-driver service** for the
day. They are not a vehicle rental with a driver wage beside it; the business
makes one agreement and pays one amount.

Worked example, as the specification states it: a budget of **9 000 EGP**, an
actual agreed fee of **8 500 EGP**, a saving of **500 EGP**. Entered once, at
the driver's assignment, belonging to the departure — independent of revenue,
of how many bookings travel, and of any discount. Asserted by
`the_estimated_vehicle_budget_is_the_whole_transportation_service`.

Corrected in: `BUSINESS_RULES.md` §2, `TARGET_ARCHITECTURE.md`, the
`JourneyDepartureEconomics` and `JourneyDepartureFactory` docblocks, the
reconciliation's transportation label, and the earlier report's worked
example. The Transportation module's own percentage-based driver
compensation is untouched — it is a different service with a different
agreement.

## 7. Vehicle capacity verification

**A documentation error in the earlier walkthrough, not an implementation
defect.** `config('journeys.vehicles')` has always seated the microbus at 8,
and the code has always selected it for a party of eight. The walkthrough text
said minibus; the code did not.

Verified by a data provider over every boundary:

| Travellers | Vehicle |
| --- | --- |
| 1 | Private car |
| 3 | Private car |
| 4 | Microbus |
| 8 | Microbus |
| 9 | Minibus |
| 16 | Minibus |

Also asserted: two Group bookings of four travellers merged onto one departure
select the Microbus (not two of anything), children count toward capacity, an
exclusive Private party of three keeps its car, and the Private 1–3 / Group
minimum 4 rules and the 13+/5–12/under-5 child pricing are unchanged.

## 8. Readiness and completion behaviour

`JourneyDepartureReadiness` answers "can this run?" whenever it is asked —
before the morning, from the departure page — and is derived every time. No
new status value was added, and it is deliberately **not** the financial
reconciliation: an expense nobody can know yet does not block preparation, and
it stays unresolved in the reconciliation regardless.

It reports: no bookings, a booking not commercially confirmable, a vehicle gap
(including a journey with no cost configured for the vehicle going out), no
driver, no agreed transportation fee, and — only where a guide applies — no
guide and no agreed guide fee. It is not asked of a completed or cancelled
departure.

Completion is unchanged and still the single authoritative action: one
transaction, no standalone booking completion, direct status mutation to
`Completed` refused by `UpdateJourneyDeparture`, cancelled and unperformed
bookings preserved without recording service, the transportation earning
recognised exactly once, the estimate and the rate frozen together, and
nothing partial left behind on failure. Settlement is not required to record
that the day physically happened. Multiple legitimate departures for one
journey on one date were already permitted — there is no unique journey/date
index — and are now asserted.

## 9. Currency migration protections

`2026_12_06_110000_correct_journey_operational_financial_model` now calls
`assertNoCurrencyWouldBeReinterpreted()` **first**, before any DDL, because
MySQL DDL is not transactional and an earlier migration in the batch may
already have succeeded.

The guard inspects the four columns whose meaning the rename fixes
(`agreed_driver_fee_amount`, `driver_fee_earned_amount`,
`agreed_guide_fee_amount`, `tour_guide_paid_amount`) and refuses if any holds
a value whose row is not already marked `EGP`. The message names each column,
its new name, the exact row count and up to twenty departure references, and
states plainly that a rename is not a conversion — a stored 200 would silently
become 200 EGP. A row already marked `EGP` migrates, with its value carried
across unchanged.

No remediation script was written, nothing is auto-converted, no historical
rate or agreement was invented, and no value is cleared to get past the guard.
Development holds 3 journeys and **0** bookings, departures and collections,
so the premise that no real commercial data exists is confirmed by
measurement, not assumed.

### Release preflight

1. On a copy of the target database, run `php artisan migrate --pretend` and
   read the pending list.
2. Run the migration on that copy. If a guard refuses, it has named the exact
   rows: take them to the owner and re-enter the amounts deliberately as
   agreed fees and itemised expenses. Do not clear them.
3. Re-run on the copy until it applies cleanly, keeping the re-entry as a
   written record.
4. Take a full backup. Apply in a quiet window: the DDL is not transactional
   and `down()` restores schema, not dropped data.
5. Afterwards, spot-check one completed departure's frozen estimate, one
   departure's reconciliation list, and one driver's three balances.

## 10. Seeder and factory compatibility

`JourneyFactory::withOperatingCosts()` configures `guide_service_item_key`
alongside its expense rows; `withoutGuideService()` and
`withOptionalGuideService()` build the other two journey shapes.
`JourneyDepartureFactory::configure()` keeps a crewed fixture's journey
consistent with it, so a fixture cannot assert a guide obligation the business
does not owe. `JourneyCustomerCollectionFactory` records the recipient and the
currency explicitly and offers `receivedByCompany()` and `instalment()`.
`JourneyDepartureExpenseFactory` is new. Every obsolete assumption is gone:
percentage compensation, separate vehicle and driver amounts, USD provider
agreements, a mandatory guide, single-payment collections and the fixed actual
expense fields.

All values are synthetic. No owner-approved price was invented, no journey
content, translation, media, itinerary or pricing configuration was altered,
and nothing can auto-publish an incompletely configured journey. Seeders were
executed only on the disposable database `vtravel_core_accept_20261207`, never
against development.

## 11. Historical integrity

One authoritative calculation, on the departure. Provider payments are
settlements, not expenses; collections and handovers are not revenue; actual
profitability is withheld while anything is unresolved; a completed
departure's estimate comes from its snapshot; its rate is immutable.

`completed_driver_id` and `tour_guide_id` are now `restrictOnDelete()`, so a
hard delete cannot orphan a frozen earning or an outstanding obligation —
asserted by a test that expects the database to refuse.
`journey_departures.driver_id` is deliberately left nullable-on-delete: it is
the current assignment, not the historical fact.

Legacy adjudication:

| Structure | Verdict |
| --- | --- |
| `journeys.expense_components` | **obsolete, removed** — consolidated into `operating_cost_items`, under a guard that refuses an unkeyed legacy row and names the journeys |
| `journey_bookings.traveler_count` | **safely derivable, removed** — `adults_count + children_count` |
| `journeys.base_adult_price` | **historical, kept** — the owner's catalogue figure; the importer and seeders preserve it and the admin form shows it read-only |
| `journey_bookings.vehicle_category` | **historical, kept** — the vehicle the quotation assumed, which a departure may legitimately differ from |

## 12. Files and migrations changed

New migrations:

- `2026_12_07_100000_add_guide_service_to_journeys_table`
- `2026_12_07_100100_protect_historical_journey_earnings_from_deletion`
- `2026_12_07_100200_consolidate_legacy_journey_structures`

Modified migration: `2026_12_06_110000_correct_journey_operational_financial_model`
(currency-reinterpretation guard).

New code: `app/Services/Journeys/JourneyDepartureReconciliation.php`,
`app/Services/Journeys/JourneyDepartureReadiness.php`,
`database/factories/JourneyDepartureExpenseFactory.php`,
`tests/Feature/Journeys/JourneyUnifiedExpenseTest.php`.

Modified code: `app/Services/Journeys/JourneyExtras.php`,
`app/Services/Journeys/JourneyDepartureCosting.php`,
`app/Models/JourneyDeparture.php`, `app/Models/JourneyBooking.php`,
`app/DTOs/Journeys/JourneyDepartureEconomics.php`,
`app/Actions/Journeys/RecordDepartureExpense.php`,
`app/Actions/Journeys/AssignTourGuide.php`,
`app/Exceptions/Journeys/JourneyDepartureException.php`,
`app/Filament/Resources/JourneyDepartureResource.php`,
`app/Filament/Resources/JourneyDepartureResource/Actions/JourneyDepartureActions.php`,
`app/Filament/Resources/JourneyResource.php`,
`app/Filament/Resources/JourneyResource/Schemas/JourneyPricingSection.php`,
`database/factories/JourneyFactory.php`,
`database/factories/JourneyDepartureFactory.php`,
`database/factories/JourneyCustomerCollectionFactory.php`,
`resources/lang/{en,ar}/admin.php`,
`resources/lang/{en,ar}/journey_setup.php`.

Tests updated to the corrected premises:
`tests/Feature/Journeys/Concerns/RecordsJourneyBookings.php`,
`JourneyDepartureOwnershipTest`, `JourneyDepartureTest`,
`JourneyFinancialIntegrityAuditTest`, `JourneyOperationalFinanceTest`,
`JourneyActualFxSnapshotTest`, `JourneyOwnerPricingTest`,
`JourneyFlexiblePricingTest`, and five files using `traveler_count`.

Documentation: `BUSINESS_RULES.md`, `TARGET_ARCHITECTURE.md`,
`IMPLEMENTATION_PLAN.md`, `PROGRESS.md`, `FINAL_REPORT.md` (superseded
sections marked).

`vendor/bin/pint --dirty --format agent` was run and fixed two style issues.

## 13. Regression results

Full default suite (`php artisan test`):
**2 055 passed · 8 failed · 0 skipped · 13 186 assertions.**
The journey directory alone, re-run after the final edit:
**395 passed, 2 755 assertions.**

The 8 failing **test cases** have two causes:

1. `FinancialIntegrityConcurrencyTest` — **7 cases**, the file's own guard
   refusing any database but its dedicated disposable one.
2. `Cms\Phase4FinalQaTest > fresh seed creates exactly the defined pages and
   sections` — **1 case**. Pre-existing CMS drift (the seeded set includes a
   `transfers` page the test's hard-coded list omits), outside this domain and
   **not corrected**, as instructed. The suite is therefore not described as
   green.

New coverage in `JourneyUnifiedExpenseTest`: **24 passed** (19 methods, one of
them a data provider over six party sizes). It asserts the
unified list (every applicable expense once, shared lines folded), the
unentered-expense gap, the four states, unplanned expenses, both obligations
refused as expenses and absent from the options, a recorded expense not
re-offered, a provider payment adding no cost, all three guide
configurations, identification by key rather than name, the combined
transportation semantics with its 9 000 / 8 500 / 500 figures, the six vehicle
boundaries, the exclusive private party, multiple departures on one date,
readiness before execution and not after completion, and the refusal to hard
delete a driver carrying a frozen earning.

### Concurrency

`FinancialIntegrityConcurrencyTest` on `vtravel_financial_fixes_20261125`:
**7 passed, 35 assertions.** These use real `Concurrency::driver('process')`
parallel processes, not sequential calls described as concurrency: two
operators completing one departure produce one earning; two first expense
recordings produce one reporting rate; concurrent reassignment, assignment and
statement closure versus backdated posting all serialize.

### Migration and seeding

On the newly created disposable `vtravel_core_accept_20261207` only:
`migrate:fresh` clean; rollback of the last six migrations clean with the
legacy names restored; the currency guard refusing on a planted non-EGP row
(`agreed_driver_fee_amount -> agreed_transportation_fee_egp: 1 row(s)
(GUARD-0001)`) with the value, the legacy names and `jcc_booking_unique` all
intact and the new names absent; the same row marked `EGP` migrating with
`200.00` carried across; the consolidation guard refusing an unkeyed legacy
component with the data intact and the column still present; a keyed legacy
row consolidating to `item_permits, item_legacy` with `expense_components` and
`traveler_count` both gone; and `migrate:fresh --seed` completing.

Development was read only (`migrate --pretend`); it was not migrated, written
to, reset or seeded. The guarded orphan-column cleanup migration was **not**
executed against it. Production was never accessed and no production
credentials were requested.

### Frontend verification

**Not performed.** No browser verification of any kind took place and no
administrator credentials were used or available. The administrator interface
was verified through Filament/Livewire component tests that mount the real
pages and invoke the real actions. Actual browser verification is reported
below as a staging prerequisite.

## 14. One numerical example

Two Group bookings of four travellers (3 adults + 1 child aged 8 each) merged
onto **one Microbus departure**. Reporting rate 50.0000 EGP per USD. All
figures are illustrative.

**Revenue (USD, read from the bookings)**

| | Adults | Child (half) | Booking total |
| --- | --- | --- | --- |
| Booking A | 3 × 120 = 360 | 60 | **420.00** |
| Booking B | 3 × 120 = 360 | 60 | **420.00** |
| | | | **840.00 USD** |

**Estimated cost (EGP) — 8 travellers, 2 bookings, 1 microbus**

| Line | Basis | Quantity | Estimated |
| --- | --- | --- | --- |
| Transportation (vehicle **and** driver, combined) | per departure | 1 | 9 000.00 |
| Attraction permits (mandatory) | per traveller | 8 | 20 000.00 |
| Lunch (mandatory) | per traveller | 8 | 4 000.00 |
| Tour guide (the journey's guide service) | per departure | 1 | 3 000.00 |
| | | | **36 000.00 EGP** |

36 000 ÷ 50 = 720.00 USD → expected profit **840.00 − 720.00 = 120.00 USD**.

**Actual cost (EGP) — one unified list, each amount entered once**

| Line | State | Actual | Variance |
| --- | --- | --- | --- |
| Transportation | agreed with the driver, at assignment | 8 500.00 | −500.00 |
| Attraction permits | incurred | 19 200.00 | −800.00 |
| Lunch | **confirmed not incurred** (included by the venue) | 0.00 | −4 000.00 |
| Tour guide | agreed with the guide, at assignment | 3 000.00 | 0.00 |
| Parking | unplanned, incurred | 150.00 | +150.00 |
| | | **30 850.00 EGP** | **−5 150.00** |

30 850 ÷ 50 = 617.00 USD → actual profit **840.00 − 617.00 = 223.00 USD**.

**Collections (USD) and settlements (EGP), never netted**

- Booking A: 200.00 to the **company** (before any driver was assigned, so no
  driver debt), then 220.00 to the **driver**. Derived status: fully paid.
- Booking B: 420.00 to the company in one payment. Fully paid.
- The driver holds 220.00 USD of company money, handed over as USD.
- The company owes the driver 8 500.00 EGP and the guide 3 000.00 EGP. Both
  are settled in EGP by the payment actions, which add **no** expense: the
  actual cost above is unchanged by paying them.
- The USD custody and the EGP obligations are tracked separately and are never
  netted against each other.

Had the lunch line been left unanswered instead of confirmed, the actual cost
and the actual profit would read **unknown**, the list would still show the
line as missing, and the departure would be flagged with incomplete actuals —
not quietly reported as 223.00 USD of profit.

## 15. Remaining limitations

- No browser verification was performed (§13).
- The CMS `Phase4FinalQaTest` failure is unrelated, still red, and left
  uncorrected, so the full suite cannot yet serve as a single release gate.
- `down()` on the structural migrations restores schema, not the data in
  dropped columns. This is stated in the migrations and is not a recovery
  path.
- Historical collections backfilled as driver receipts, which is right for
  every row that existed; an office receipt taken before that change cannot be
  distinguished retrospectively.
- Admin usability — navigation, dashboard and layout — was deliberately not
  touched. It is the separate workstream that follows Core acceptance.

## 16. Core acceptance recommendation

**GO for Core acceptance**, with the browser verification and the CMS test
treated as prerequisites of the next stage rather than of this one.

Every rejected issue has a verified root cause and a correction that removes
the duplication rather than warning about it: one entry point per amount, one
list per departure, one explicit relationship for the conditional guide, and
no artificial zeros anywhere. The integrity corrections refuse rather than
guess. The regression results are stated exactly as measured.

### Staging prerequisites

1. Perform the actual browser verification of the departure reconciliation,
   the expense form's refusal, the readiness panel and the three guide
   configurations, with real administrator credentials.
2. Run the §9 preflight against a copy of the staging database and read what,
   if anything, the guards refuse.
3. Exercise one full lifecycle by hand: configure, quote, confirm, collect
   partially, assign, reconcile, complete, settle.
4. Fix or formally accept the CMS test so the suite can gate the release.

### Production prerequisites

1. Staging signed off by the owner, including the reconciliation screen.
2. A full backup, and the §9 preflight run against a copy of production with
   any refusal remediated **with the owner** before the migration runs there.
3. A quiet window: the DDL is not transactional.
4. Post-release spot checks: one completed departure's frozen estimate, one
   reconciliation list, one driver's three balances.
5. The deployment itself remains outside this work — nothing was committed,
   pushed or deployed.
