# Batch 5 — final backend verification and acceptance review

## Owner engineering acceptance and checkpoint authorization

The owner reviewed and accepted Batch 5 as the final backend engineering verification milestone and authorized its local Git checkpoint. Earlier conditional recommendations and uncommitted Git snapshots below record the verification-time state. Engineering acceptance does not constitute production release approval or final owner operational UAT acceptance.

Still outstanding: public frontend implementation and customer-facing browser verification; owner operational UAT including optional-guide and authorized private-sharing browser scenarios; unrelated CMS seed assertion disposition; commercial journey configuration and seeder preparation; staging migration and deployment rehearsal; production database safeguards and backup verification; final documentation and AI rules work; production deployment approval; post-release verification.

Optional-guide and authorized private-sharing evidence remains automated verification, not browser verification. The linear derived-state scanning limitation and existing financial-period timezone semantics are preserved. The 48-hour cancellation policy is unchanged. This checkpoint authorizes no frontend implementation, push, merge or deployment. No tests were rerun for the checkpoint.


Review date: 8 December 2026 (Africa/Cairo). Status: verification completed; uncommitted owner review. Backend engineering recommendation: **CONDITIONAL GO**.

## 1. Starting checkpoint

Started clean on `admin-usability-batch-4`, HEAD `7ebafd0b122f7c1d2abf96bfb65f84475927cafb`, parent `334cbd622c8fe926c4e3d5522b175a824386f021`. Created `admin-usability-batch-5` from that checkpoint. No reset or discard. Accepted Journey Core and Batches 1–4 were preserved. The earlier 2,258-pass result predates final Batch 4 presentation changes; it is historical evidence, not this batch's baseline.

## 2. Executive summary

Actual independent concurrent collection races passed. A demonstrated UTC/Cairo operational-calendar defect was reproduced and corrected through one explicit date source; UTC event storage and financial periods remain unchanged. A company-received cash history line incorrectly said “collected by driver”; its EN/AR prefix is now receiver-neutral. No financial calculation, locking rule, settlement rule, commercial price or currency boundary was changed.

Two complete local browser operations were exercised, plus an independent public-HTTP/domain-action financial walkthrough. Browser and read-only stored-state evidence agree. Engineering, frontend integration and production release recommendations are separate in section 33.

## 3. Accepted requirements verified

| Previously outstanding requirement | Disposition | Evidence |
|---|---|---|
| Genuine concurrent customer collection | Verified and closed | Independent process/MySQL races A–E; sections 6–8 |
| Cairo operational dates | Failed and corrected | Five pre-correction failures; shared helper and 13 focused cases |
| Complete private and merged-group operation | Verified and closed for synthetic backend/admin execution | Browser operations, stored values, independent integrated test |
| Public backend contracts | Verified and closed for backend contracts | 141 API tests; HTTP creation, confidential-key checks, large-party requests |
| Public customer-facing browser integration | Still outstanding | No public frontend browser work claimed |
| Owner operational acceptance | Still outstanding | This report and screenshots are evidence for owner UAT |
| Linear derived-state scanning | Existing accepted limitation | No speculative persistence, cache or SQL rewrite |

Final test status and failure identities are recorded in section 27. Separate release prerequisites are not represented as completed checks.

## 4. Verification environment

Repository `/Users/hanafawy/Herd/thevtravel-backend`; Laravel 13.39.0, Filament 5.11.0, PHP 8.4, PHPUnit 13.4.5. Actual app database independently checked as `vtravel_usability_20261207`; automated database `vtravel_testing`; concurrency database `vtravel_financial_fixes_20261125`. Local migrations all reported Ran, none Pending. No migration was run against the persistent usability database.

The original local profile used external sandbox SMTP/database queues. During synthetic browser mutations only, mail was changed to array, queue to sync and broadcasts to null. The original environment bytes were privately backed up and restored byte-for-byte after browser work. No credential is included here. Test environments retain their own isolated configuration. No write to `vtravel`, production access or live payment occurred.

## 5. Complete lifecycle scenario matrix

| Scenario | Starting state and action path | Expected / actual result | Evidence type |
|---|---|---|---|
| Publication | Browser-created incomplete draft, resolve blockers, Publish | 45 blockers refused publication; complete saved journey published | Actual browser + stored record |
| Private, no guide | New quote → admin booking → confirmation → company deposit → new departure → unified crew/cost sheet → complete → customer/provider settlement | USD30 agreement, EGP1180 actual cost, USD6.40 profit, customer0 outstanding, transportation paid1000 | Actual browser + read-only DB |
| Group 4 + 4 | Two new confirmed USD600 agreements → multi-selection → one Microbus/crew → completion → actual expenses/payments/collections/handover | Revenue1200; actual33450 EGP; profit531 USD; customer500 outstanding; driver receivable100 | Actual browser, DB and independent automated fixture |
| Authorized private sharing | Existing `JourneyDepartureOwnershipTest` action scenario | Private agreement/snapshot unchanged; authorized admin, reason and time recorded; six travellers share one departure | Automated; not claimed as browser work |
| Guide mandatory / optional selected / optional unselected / absent | Existing guide configuration, unified sheet, ownership and reconciliation cases | Exactly one applicable guide fee; no fee where guide does not apply | Automated; mandatory and absent also browser verified |
| Exceptional / stale / unauthorized / historical | Existing lifecycle, financial-integrity, workspace and Transportation suites | Server-side refusals, atomicity and preserved historical amounts | Automated |

Factories prepare legitimate automated prerequisites; they are not represented as browser-created records or publication actions. Browser scenarios used supported forms and authoritative actions, with no direct database status, assignment or completion bypass.

## 6. Concurrent customer collection methodology

`Batch5CollectionConcurrencyTest` uses guarded MySQL and Laravel's process driver. Both children purge inherited connections, obtain distinct `CONNECTION_ID()` values and load the booking/collections before contention. A ready-file barrier starts the race. A `QueryExecuted` listener pauses worker 0 only after the action's own booking `FOR UPDATE` has acquired its lock. Worker 1 enters its real action while that lock is held for 300ms. The test does not add a lock that could conceal missing action locking.

Assertions require distinct worker PIDs/connections, observed action locks and worker-1 SQL lock wait of at least 150ms. A–D each repeat three times. Price adjustment and cancellation run in both lock orders. Each run asserts exact totals, collection counts, ledger custody, duplicate identity where applicable, primary audit counts and absence of orphan collections. The existing seven financial contention cases remain intact.

## 7. Actual concurrent worker outcomes

Initial proof: 8 passed, 190 assertions, 77.20s; 16 contended worker pairs. Waiting SQL durations were 321.08–343.63ms. Every pair used different PIDs and MySQL connections. Rejections were domain refusals, not deadlock/time-out substitutes. The final expanded run and exact worker table follow.

Final expanded run: **15 passed, 0 failed, 0 skipped, 225 assertions, 156.85s**. Original seven cases plus eight new cases. Final collection wait range304.15–357.86ms.

| Scenario / repetition or first action | Worker0 PID / connection / outcome | Worker1 PID / connection / outcome | Worker1 SQL wait |
|---|---|---|---:|
| overcollection / 1 | 10631 / 86243 / recorded | 10632 / 86242 / rejected | 357.86ms |
| overcollection / 2 | 10681 / 86245 / recorded | 10682 / 86244 / rejected | 339.84ms |
| overcollection / 3 | 10741 / 86246 / recorded | 10742 / 86247 / rejected | 333.06ms |
| partials / 1 | 10887 / 86252 / recorded | 10888 / 86251 / recorded | 311.69ms |
| partials / 2 | 10950 / 86253 / recorded | 10951 / 86254 / recorded | 304.15ms |
| partials / 3 | 11045 / 86255 / recorded | 11046 / 86256 / recorded | 316.46ms |
| duplicate / 1 | 11144 / 86261 / recorded | 11145 / 86260 / recorded | 332.18ms |
| duplicate / 2 | 11206 / 86263 / recorded | 11207 / 86262 / recorded | 319.31ms |
| duplicate / 3 | 11256 / 86264 / recorded | 11257 / 86265 / recorded | 320.89ms |
| mixed_recipients / 1 | 11360 / 86269 / recorded | 11361 / 86270 / recorded | 316.44ms |
| mixed_recipients / 2 | 11410 / 86271 / recorded | 11411 / 86272 / recorded | 315.32ms |
| mixed_recipients / 3 | 11470 / 86274 / recorded | 11471 / 86273 / recorded | 309.47ms |
| adjust / change first | 11563 / 86279 / adjusted | 11564 / 86278 / rejected | 304.91ms |
| adjust / collection first | 11664 / 86284 / recorded | 11665 / 86283 / rejected | 310.93ms |
| cancel / change first | 11754 / 86288 / cancelled | 11755 / 86289 / rejected | 307.13ms |
| cancel / collection first | 11859 / 86293 / recorded | 11860 / 86294 / cancelled | 321.89ms |

## 8. Final concurrent financial database states

Each primary fixture starts with USD100 received by the company.

| Race | Outcome | Final collected | Outstanding | Driver receivable | Receipt count |
|---|---|---:|---:|---:|---:|
| A: price400, competing200+200 | One accepted, other exceeds remaining balance | 300 | 100 | 200 | 2 |
| B: price600, competing200+200 | Both accepted once | 500 | 100 | 400 | 3 |
| C: same idempotency key | Both calls return the same new receipt ID | 300 | 100 | 200 | 2 |
| D: company200 and driver200, price600 | Both accepted; company total300 | 500 | 100 | 200 | 3 |

Price reduction to250 first refuses the later200 collection: collected100, agreed250. Collection first makes collected300; a reduction below that floor is refused, agreement stays400. Cancellation first refuses collection, preserving100; collection first preserves the300 receipt history after cancellation. No new refund/cancellation policy was invented. The disposable concurrency schema is rebuilt by teardown; the asserted states and actual worker evidence are retained in logs rather than left as persistent business fixtures.

## 9. Operational timezone findings and correction

At UTC `2026-12-07 22:30`, Cairo is already 8 December. Before correction, Today selected the 7th, public quote and departure creation accepted the past Cairo day, completion refused the current Cairo day, and the guide's upcoming list included the previous day. These failures were reproduced before their corrections.

`JourneyBusinessDate::today()` reads `journeys.operational_timezone = Africa/Cairo`. Date-only comparisons use calendar `Y-m-d` values, avoiding accidental comparisons between UTC-midnight and Cairo-midnight instants. Applied to dashboard labels/queries, Today/tomorrow/upcoming, overdue unassigned, model scopes, guide upcoming, admin minimum dates, public quote/booking validation, authoritative create/schedule and completion guards. Same-date crew conflict warnings compare the selected travel day and remain advisory.

Winter midnight cases test 21:59:59/22:00 UTC; summer cases test 20:59:59/21:00 UTC using IANA Cairo DST, not a fixed offset. Completion on Cairo's current day keeps its actual UTC execution timestamp. Future completion remains refused. Global `app.timezone` remains UTC. Financial statement boundaries, effective payment times, audit execution times and historical timestamp interpretation are untouched. The separate 48-hour cancellation-notice policy and birth-date validation were not silently reinterpreted.

## 10. Journey publication verification

Browser-created journey10, `test-only-batch-5-complete-operation`, began as a draft with 45 visible blockers. Publish confirmation produced the meaningful refusal notification. Filled English/French/German/Russian/Chinese/Ukrainian required content, destination, two itinerary stops with all six titles, existing local cover media, vehicle costs, all twelve markup tiers and an opaque mandatory permits expense. Saved readiness became complete; Publish succeeded and status showed Published/Archive. Slug was generated from the English title and preserved across subsequent edits.

This is synthetic test copy in all locale fields, not a claim of professionally translated commercial content. Existing guide fixtures provided optional/mandatory/absent configurations; automated publication/pricing suites cover optional expense translations, policy and guide blockers. No commercial journey was edited and no publication requirement was weakened.

## 11. Pricing and child-policy verification

Existing authoritative pricing, party rules, child discount, flexible/owner pricing and public tests cover Private1/2/3; Group4/8/9/12; 13/16 and above-capacity inquiries; storage ceiling255 and rejection above it; age4/5/12/13; mixed parties, infants occupying seats, mandatory/optional expenses, markup and rounding, missing costs/rate and null unavailable prices. New HTTP cases explicitly create unpriced 13/16/17/255-person requests without treating them as assignable vehicle capacity. The browser's private2 quote30 and group4 quote600 matched their saved original agreements.

Automatic-price ceiling12, operational ceiling16 and request ceiling255 remain distinct. No rule/formula/value was modified. Final Journey and public-contract scope results are in section 27.

## 12. Private lifecycle verification

Browser booking19 `JNY-4T8TE5PR`: synthetic journey10, two adults, 8 December, Private car. Quote and confirmation USD30; company receipt10 left20. New departure14 `DEP-M4F87P5Z` assigned that confirmed booking, synthetic driver2, combined transportation1000EGP, permits180EGP. Roomier Microbus substitution was advisory and permitted. No guide controls or obligation applied.

Ready → completed atomically. Transportation1000EGP paid after completion; final company receipt20 left zero customer outstanding. Actual1180EGP /23.60USD; profit6.40USD. Both receipts have `received_by=company`, `driver_id=NULL`; no driver cash receivable was created. No duplicated vehicle/driver cost was entered.

## 13. Merged group lifecycle verification

Browser bookings20 `JNY-MCPPP8ZS` and21 `JNY-CDWSLH8M`, each four adults at USD600, retain their references and original/final agreements. Multi-select assigned both together to departure15 `DEP-GKD7CUQS`, eight passengers, one Microbus, driver2, guide1. One transportation8500EGP agreement and one guide2400EGP agreement.

Ready while remaining actual expenses were unknown; legitimate completion then marked both bookings completed. Post-completion reconciliation and payments remained available. The browser and independent integrated test produce the values in section 17. Existing merge tests cover children counting toward capacity, overflow, duplicate/incompatible assignment and atomic refusal.

## 14. Authorized private-to-shared verification

Automated `JourneyDepartureOwnershipTest::test_an_authorized_private_booking_joins_a_group_without_changing_its_agreement` exercises the actual assignment action with a reason. It verifies the authorized admin/time/reason, unchanged Private type, original price/breakdown/rate and six-passenger shared operation. Missing authorization reason is refused in both directions. Assignment permissions and atomic multi-booking refusal are separately covered. The financial integrity suite separately exercises reasoned agreed-price changes, original-quote preservation and refusal below already-collected money; sharing does not bypass those authoritative price rules. This scenario was not repeated through the browser; that distinction is intentional and preserved.

## 15. Conditional guide verification

Mandatory guide is browser verified on departure15; no guide is browser verified on departure14. `JourneyGuideServiceConfigurationsTest`, guide association, unified cost sheet and reconciliation tests cover selected/unselected optional guide, mandatory guide, absent guide, selector choices, stale/current configuration and exactly one guide line across merged bookings. Guide service cannot be duplicated as a generic expense. Optional guide was automated-test verified, not browser selected in this batch.

## 16. Unified expense reconciliation verification

Browser sheet assigned crew/agreements and recorded planned/unplanned costs. Group readiness stayed independent of unanswered actuals; completion preceded actual recording. Existing `DepartureUnifiedCostSheetTest` verifies missing/pending/incurred/explicit0/not-incurred distinctions, correction, grouped transaction rollback, ignored empty additions, unauthorized crafted blocks, immutable reporting rate and post-completion restriction to expenses rather than crew agreements. Missing actual cost remains null; it is not zero or invented profit.

## 17. Independent numerical financial walkthrough

| Measure | Independent expected | Actual browser and automated result |
|---|---:|---:|
| Agreed customer revenue | 600+600 = USD1200 | USD1200 |
| Estimate transport/guide/permits/lunch | 9000+3000+20000+4000 = EGP36000 | EGP36000 |
| Estimated USD cost / profit at50 | 720 /480 | 720 /480 |
| Actual transport/guide/permits/lunch/additional | 8500+2400+19200+3200+150 = EGP33450 | EGP33450 |
| Actual USD cost / profit at50 | 669 /531 | 669 /531 |
| Favorable cost variance | EGP2550 | Service actual-minus-estimate = -2550 |
| Customer collections | Company400 +driver300 = USD700 | USD700 |
| Customer outstanding | 1200−700 = USD500 | Booking20:200; booking21:300 |
| Driver receivable after handover | 300−200 = USD100 | USD100 |
| Transportation / guide obligations after payment | EGP0 /0 | Paid8500 /2400 |
| Cost/profit after provider payments | EGP33450 /USD531 | Unchanged |

Read-only SELECT independently verified completion identities, original/final agreements, receiving parties, receipt amounts, frozen estimate36000/720/revenue1200/profit480, reporting50, actual expense rows19200/3200/150 and provider payment fields. The integrated test uses an isolated driver; the persistent browser driver also has earlier synthetic EGP history, so its global EGP summary must not be mistaken for this departure's scoped obligation. Handovers do not reduce EGP obligations and EGP payments do not reduce USD custody.

## 18. Completion and exceptional lifecycle verification

Existing tests cover future refusal, current-day completion, repeated completion refusal, atomic completion of performed bookings, cancelled/unperformed semantics, incompatible/duplicate/overflow assignment, stale reassignment, cancellation preserving receipts and payments, and closed operation protections. Legitimate post-completion reconciliation/settlement is browser verified. Real races cover cancellation/price adjustment versus collection. No new no-show, refund, cancellation fee, rescheduling or early-completion policy was added.

## 19. Historical financial integrity

The independent integrated fixture changes synthetic current vehicle costs, expense name/cost and configured FX to70 after completion, then verifies original quotations, frozen36000 estimate, reporting50 and531 profit remain unchanged. This configuration lives only inside disposable tests. Existing historical suites verify optional identities/names, actual receiving driver despite reassignment, completed driver/guide and recorded payments/audit, deletion protection and closed periods. Persistent commercial costs/rate were never changed.

## 20. Dashboard and list consistency

Final browser dashboard: pending7, awaiting departure3, Today3 including2 completed, requiring preparation8, reconciliation2, customer balances3476USD, driver receivables250USD, earned transportation2500EGP, guide payable3000EGP. Before the new browser operations: Today1, customer2976, driver150; other final counts are the same. Delta +500 customer balances and +100 driver receivable matches this batch's group operation; prior fixture obligations remain.

EN/AR dashboard links and visible completed rows verified. Existing Batch4 tests verify same-request refresh, authorized financial filters, readiness/reconciliation semantics, beyond-first-page matching and query counts. Linear derived-state dataset scanning is still accepted at current scale; no performance scalability claim is made beyond that.

The USD indicator is **Company receivables from drivers**, backed by `DriverLedger::companyReceivable`: collections less net handovers, driver-funded refunds and recorded USD settlement offsets, including legitimate Transfer offsets. It is not gross physical cash custody. It does not net EGP Journey provider obligations. The accurate label/subtitle and accepted two-column monetary hierarchy are preserved.

## 21. Authorization verification

Actual browser: super-admin ran publication/lifecycles. Existing restricted operational account saw operations-only dashboard and direct departure details without financial regions, reconciliation filter counts or mutation controls. Owner session restored English. No existing role was granted broader rights.

Passing automated Admin/Auth/Batch4/Journey/Transportation scopes cover content manager, no-finance dispatcher, view-only reader, direct unauthorized actions, collection, transportation/guide payment, expense/crew assignment, completion, sharing, financial history/statements and serialized Livewire leakage. Server action refusal is tested separately from hidden controls. Catalogue synchronization, idempotence and preservation of customized role/pivot assignments are verified in disposable tests; no broad super-admin bypass was added.

## 22. Public API contract verification

Routes inspected with Artisan: journey catalogue/filters/detail, price quote, booking POST, published reviews/traveler moments and token-scoped review endpoints. There is no general customer booking lookup/management API to invent or promise. Existing legitimate review context behavior remains covered.

New recursive checks exercise catalogue/detail/quote/acknowledgement, exclude draft journeys and internal cost/markup/FX/profit/provider/admin/driver fields, and prove crafted administrative price/status/driver fields cannot change the stored pending request. Existing tests cover all supported locales/fallbacks, stale/expired/tampered quotes, optional services/child prices, validation and preview isolation. Draft preview remains local-origin and was not sent to production.

Frontend adaptations for the next workstream: render backend-calculated USD prices and null price-on-request distinctly; request a fresh signed quote for priced parties and submit its token; handle stale-quote422 by showing the returned updated quote; preserve stable selected-option keys; use supplied booking types/limits/age policy; distinguish pending request acknowledgement from confirmation; use Cairo calendar travel dates. Do not derive confidential costs or invent zero prices. No frontend repository was modified or customer-facing browser verification claimed.

## 23. Migration and permission-upgrade verification

All accepted local migrations were already applied. Fresh-install seeder and permission-catalogue tests exercise authorized disposable installs/upgrades, idempotence and custom role preservation. New guarded migration tests reconstruct legacy columns only in `vtravel_testing` and invoke the accepted migration: USD agreement200 refuses currency reinterpretation; separate vehicle cost9000 refuses destructive drop; unkeyed legacy expense500 refuses consolidation before writing. Values and legacy columns remain after refusal. Teardown rebuilds the disposable schema, including around irreversible DDL.

These synthetic checks do not prove production preflight. Backups, real-data guard inspection, explicit migration plan and staging rehearsal remain release prerequisites. No new migration or dependency was introduced.

## 24. Browser verification and screenshot index

Actual styled Chrome browser; English/Arabic. Screenshots are unmodified browser JPEGs under `screenshots/`, with Batches1–4 retained. Some full-page captures show sticky-header stitching from the browser; none are PHP renders, mockups or generated images.

- [b5-publication-blockers.jpg](screenshots/b5-publication-blockers.jpg) — Incomplete browser draft and publication blockers.
- [b5-journey-published.jpg](screenshots/b5-journey-published.jpg) — Published synthetic journey and complete saved readiness.
- [b5-private-live-quotation.jpg](screenshots/b5-private-live-quotation.jpg) — Private live USD30 quotation.
- [b5-private-partial-collection.jpg](screenshots/b5-private-partial-collection.jpg) — Private company deposit and USD20 balance (before prefix copy correction).
- [b5-private-unified-cost-sheet.jpg](screenshots/b5-private-unified-cost-sheet.jpg) — Private crew agreement and permits entry.
- [b5-private-completed.jpg](screenshots/b5-private-completed.jpg) — Final completed private departure and settled costs.
- [b5-private-settled.jpg](screenshots/b5-private-settled.jpg) — Private realized economics and transportation settlement.
- [b5-private-customer-paid.jpg](screenshots/b5-private-customer-paid.jpg) — Private customer paid in full (before prefix copy correction).
- [b5-group-live-quotation.jpg](screenshots/b5-group-live-quotation.jpg) — Four-person group live USD600 quotation.
- [b5-multi-booking-selection.jpg](screenshots/b5-multi-booking-selection.jpg) — Two confirmed bookings selected together.
- [b5-group-ready-unreconciled.jpg](screenshots/b5-group-ready-unreconciled.jpg) — Eight-person Microbus ready with unresolved actual expenses.
- [b5-group-reconciled.jpg](screenshots/b5-group-reconciled.jpg) — Completed group actual33450EGP/profit531USD.
- [b5-group-provider-settled.jpg](screenshots/b5-group-provider-settled.jpg) — Transportation8500EGP and guide2400EGP paid.
- [b5-group-completed-ar.jpg](screenshots/b5-group-completed-ar.jpg) — Arabic completed group workspace.
- [b5-driver-receivable.jpg](screenshots/b5-driver-receivable.jpg) — Driver USD100 receivable after USD200 handover.
- [b5-dashboard-en.jpg](screenshots/b5-dashboard-en.jpg) — Final loaded English owner dashboard.
- [b5-dashboard-ar.jpg](screenshots/b5-dashboard-ar.jpg) — Final loaded Arabic owner dashboard.
- [b5-restricted-dashboard.jpg](screenshots/b5-restricted-dashboard.jpg) — Restricted English operations-only dashboard.
- [b5-restricted-dashboard-ar.jpg](screenshots/b5-restricted-dashboard-ar.jpg) — Restricted Arabic operations-only dashboard.
- [b5-restricted-departure.jpg](screenshots/b5-restricted-departure.jpg) — Restricted direct completed-departure view without finance.

- [b5-receipt-history-en.jpg](screenshots/b5-receipt-history-en.jpg) — Corrected receiver-neutral company receipt history in English.
- [b5-receipt-history-ar.jpg](screenshots/b5-receipt-history-ar.jpg) — Corrected receiver-neutral company receipt history in Arabic.

## 25. Verified defects and root causes

| Finding | Classification | Root cause | Correction / proof |
|---|---|---|---|
| Operational day disagreed with Cairo near midnight | Blocking operational defect | UTC `now/today` applied to travel calendar dates | One configured date source; five pre-correction failures; 13 date tests |
| Company receipt called driver collection | Minor presentation defect | Driver-specific shared history translation prefix | Receiver-neutral EN/AR copy; failing-before/passing-after rendered test and final actual browser captures |

No demonstrated critical financial/security defect. Initial test-authoring errors (unspecified factory booking type and nonexistent traveller-count method) were corrected in tests, not misclassified as application defects. Browser reactive updates sometimes required observing the settled state/reloading; no silent successful outcome was assumed from an initial click.

## 26. Exact implementation corrections

Added `app/Support/Journeys/JourneyBusinessDate.php` and the focused Cairo configuration. Replaced only relevant operational day sources in four actions, two public requests, two Journey model scopes, TourGuide upcoming, operational queries/widget and three Filament scheduling form locations. Updated only the history-prefix translations for the receipt presentation issue. No changes to pricing services, DriverLedger, settlement actions, collection transactions, schema or authorization rules.

## 27. Exact automated test results

| Verification scope | Passed | Failed | Skipped | Assertions | Runner duration |
|---|---:|---:|---:|---:|---:|
| Baseline against final Batch4 checkpoint | 2261 | 8 | 0 | 14167 | 341.68s |
| Final focused: operational date, independent lifecycle, public contract, migration guards, booking admin | 32 | 0 | 0 | 264 | 38.37s |
| Journey directory + owner pricing + flexible pricing + actual FX snapshot | 664 | 0 | 0 | 4003 | 189.02s |
| Admin + Auth/Admin + Batch4 + fresh installation | 322 | 0 | 0 | 1673 | 46.99s |
| Transportation + Journey finance/history/ownership/settlement | 348 | 0 | 0 | 1534 | 45.13s |
| Public API + quote/party/child/guide/review/preview contracts | 141 | 0 | 0 | 959 | 22.21s |
| Final complete backend, after all substantive corrections | 2284 | 16 | 0 | 14378 | 428.54s |
| Final expanded dedicated concurrency | 15 | 0 | 0 | 225 | 156.85s |

Final Pint: `vendor/bin/pint --dirty --format agent` passed. `git diff --check` passed. Scopes overlap and must not be added together as distinct cases. The 664-case targeted Journey run preceded the last guide-upcoming date replacement; its affected behavior was then covered by the final focused run and every Journey test was re-executed in the final complete backend run.

Full-suite failure identities (16 total):

- `Cms\Phase4FinalQaTest::test_fresh_seed_creates_exactly_the_defined_pages_and_sections` (1): existing seeded `transfers` page versus hardcoded expected page keys.
- `FinancialIntegrityConcurrencyTest::test_closure_and_backdated_posting_serialize_in_both_orders` (2 datasets: close-first and post-first).
- `FinancialIntegrityConcurrencyTest::test_two_operators_cannot_reassign_the_same_booking_twice` (1).
- `FinancialIntegrityConcurrencyTest::test_competing_reassignments_cannot_overfill_the_replacement_departure` (1).
- `FinancialIntegrityConcurrencyTest::test_concurrent_first_actual_recordings_cannot_replace_the_first_fx_snapshot` (1).
- `FinancialIntegrityConcurrencyTest::test_two_operators_cannot_complete_the_same_departure_twice` (1).
- `FinancialIntegrityConcurrencyTest::test_competing_first_assignments_cannot_overfill_a_departure` (1).
- `Batch5CollectionConcurrencyTest::test_real_competing_customer_collections_preserve_exact_financial_effects` (4 datasets: overcollection, partials, duplicate, mixed receivers).
- `Batch5CollectionConcurrencyTest::test_collection_serializes_with_price_adjustment_and_cancellation` (4 datasets: adjustment/cancellation, each in both lock orders).

All fifteen concurrency failures are intentional environment guard exceptions on `vtravel_testing`, before destructive setup. Final dedicated outcomes are listed separately above. No unexpected application failure was found.

Raw stdout for the named scopes is retained in ignored `storage/app/private/b5-{baseline,focused-final,journeys-final,admin-final,financial-final,api-final,full-final,concurrency-final,pint-final}.log` files, with file mode0600. Original pre-correction and initial race logs are also retained. Runner durations above come from actual test output.


Baseline failure: CMS hardcoded nine-page-key assertion conflicts with current seeded `transfers` page. Dedicated concurrency cases deliberately refuse the ordinary testing database. These tests were preserved; none was weakened, removed or skipped to manufacture green output. Expanded guard counts must be reported from the actual final full run.

## 28. Affected files

- `app/Actions/Journeys/CompleteJourneyDeparture.php`
- `app/Actions/Journeys/CreateJourneyBooking.php`
- `app/Actions/Journeys/CreateJourneyDeparture.php`
- `app/Actions/Journeys/UpdateJourneyBookingSchedule.php`
- `app/Filament/Resources/JourneyBookingResource.php`
- `app/Filament/Resources/JourneyBookingResource/Actions/JourneyBookingActions.php`
- `app/Filament/Resources/JourneyDepartureResource.php`
- `app/Filament/Widgets/OperationalOverview.php`
- `app/Http/Requests/Api/Public/Journeys/JourneyBookingRequest.php`
- `app/Http/Requests/Api/Public/Journeys/JourneyPriceQuoteRequest.php`
- `app/Models/JourneyBooking.php`
- `app/Models/JourneyDeparture.php`
- `app/Models/TourGuide.php`
- `app/Services/Journeys/JourneyOperationalQueries.php`
- `app/Support/Journeys/JourneyBusinessDate.php`
- `config/journeys.php`
- `resources/lang/ar/admin.php`
- `resources/lang/en/admin.php`
- `tests/Feature/Batch5CollectionConcurrencyTest.php`
- `tests/Feature/Batch5IntegratedLifecycleTest.php`
- `tests/Feature/Batch5MigrationGuardTest.php`
- `tests/Feature/Batch5OperationalDateTest.php`
- `tests/Feature/Batch5PublicContractTest.php`
- `tests/Feature/Journeys/JourneyBookingAdminTest.php`

Locally preserved documentation: `docs/usability-testing/BATCH_5_REPORT.md` and `BATCH_5_PROGRESS.md`. Browser screenshots remain ignored. No other source area was changed.

## 29. Remaining limitations

Linear derived-state scanning remains accepted at present dataset size. Operational calendar discrepancy is corrected; historical UTC timestamps and financial-period timezone remain intentionally unchanged. Aggregate departure reporting uses one frozen FX rate; expense-date FX is not a supported new feature. Browser test content is synthetic, and persistent driver/provider totals include earlier synthetic records.

Public frontend integration/customer browser verification and owner final operational acceptance remain outstanding. Optional-guide and authorized private-sharing branches are automated-test verified, not repeated through browser here. An existing Arabic crew conflict term renders “Driver conflict” in English, although the advisory message is Arabic; this is a non-blocking pre-existing presentation limitation, not a financial or authorization defect. Unrelated CMS seed assertion remains a release-readiness item. Synthetic migration proof does not replace staging/production data preflight.

## 30. Unresolved owner decisions

Owner must accept/correct the unrelated CMS seed assertion before release and approve final commercial configuration/UAT. No new commercial interpretation was needed for collection races. The 48-hour cancellation notice still uses its existing event/calendar semantics; it was not changed under the operational dashboard correction. Any proposed change to that commercial boundary needs separate owner consideration, not a silent global-timezone change.

## 31. Remaining release prerequisites

Public frontend integration, real customer-facing browser flows, owner-approved commercial content/pricing and seeder preparation, CMS correction/explicit acceptance, staging migration/deployment preflight and backups, production safeguards, owner UAT, final AI rules/documentation work if separately authorized, deployment approval and post-release verification. This batch does not authorize production release or frontend implementation.

## 32. Git and database status

Branch `admin-usability-batch-5`; HEAD remains `7ebafd0b122f7c1d2abf96bfb65f84475927cafb`, parent `334cbd622c8fe926c4e3d5522b175a824386f021`. Final Git state: **18 modified tracked files, 6 untracked source/test files, nothing staged**. No new commit.

```text
 M app/Actions/Journeys/CompleteJourneyDeparture.php
 M app/Actions/Journeys/CreateJourneyBooking.php
 M app/Actions/Journeys/CreateJourneyDeparture.php
 M app/Actions/Journeys/UpdateJourneyBookingSchedule.php
 M app/Filament/Resources/JourneyBookingResource.php
 M app/Filament/Resources/JourneyBookingResource/Actions/JourneyBookingActions.php
 M app/Filament/Resources/JourneyDepartureResource.php
 M app/Filament/Widgets/OperationalOverview.php
 M app/Http/Requests/Api/Public/Journeys/JourneyBookingRequest.php
 M app/Http/Requests/Api/Public/Journeys/JourneyPriceQuoteRequest.php
 M app/Models/JourneyBooking.php
 M app/Models/JourneyDeparture.php
 M app/Models/TourGuide.php
 M app/Services/Journeys/JourneyOperationalQueries.php
 M config/journeys.php
 M resources/lang/ar/admin.php
 M resources/lang/en/admin.php
 M tests/Feature/Journeys/JourneyBookingAdminTest.php
?? app/Support/Journeys/JourneyBusinessDate.php
?? tests/Feature/Batch5CollectionConcurrencyTest.php
?? tests/Feature/Batch5IntegratedLifecycleTest.php
?? tests/Feature/Batch5MigrationGuardTest.php
?? tests/Feature/Batch5OperationalDateTest.php
?? tests/Feature/Batch5PublicContractTest.php
```

Final process check: no mutation test process or intentional concurrency worker remains active.

Original environment restored exactly; local app remains on usability database. Only synthetic persistent rows described above were created, and existing synthetic driver/guide records received the recorded activity. Original `vtravel` untouched. Disposable databases were migrated/rebuilt only by their guarded tests. Screenshots, environment profiles, credentials and LOCAL_ACCESS remain ignored/unstaged. Report/progress preserved locally despite `/docs/` ignore. No push, merge, deploy or Batch5 commit.

## 33. Backend acceptance recommendation

**Administrative/backend engineering: CONDITIONAL GO.** The accepted lifecycle, financial invariants, concurrent collections, historical protection and authorization have passed the recorded verification. The Cairo date defect and receipt wording are corrected with regression evidence. Owner review must accept these focused corrections and final operational UAT; the unrelated CMS seed assertion needs a separate correction or explicit acceptance. That failure is not concealed behind the otherwise passing Journey/financial checks.

**Public frontend integration: suitable for the next integration workstream**, with the contract requirements in section 22. Actual customer-facing browser verification remains outstanding; no frontend implementation was begun here.

**Production release: NOT READY / not approved.** Complete the prerequisites in section 31, including staging/data safeguards, commercial setup, CMS disposition and owner UAT/deployment approval. No production access or deployment was performed.

Stop point: final evidence/report/progress preserved on the uncommitted Batch5 branch. No commit, push, merge or deploy before owner acceptance.
