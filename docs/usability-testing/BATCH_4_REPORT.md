# TheVTravel — Admin Usability Batch 4 implementation report

Status: the owner accepted Batch 4 subject to three limited presentation corrections. All three corrections are now implemented and verified. This report is included in the authorized local Batch 4 checkpoint on `admin-usability-batch-4`, directly after parent `334cbd622c8fe926c4e3d5522b175a824386f021`. No push, merge or deployment is authorized or performed. Batch 5 has not begun. The earlier full regression results below remain historical evidence; the final presentation-only corrections received the focused verification recorded in section 20.

## 1. Starting checkpoint and branch

Started from clean `admin-usability-batch-3`, HEAD `334cbd622c8fe926c4e3d5522b175a824386f021`. Created `admin-usability-batch-4` from that checkpoint. No upstream, commit, push, merge or deployment was introduced.

## 2. Executive summary

The landing dashboard now shows operational work first, a compact today/tomorrow departure table second, authorized financial/reconciliation indicators third, and the existing support/analytics indicators last. Lists expose matching operational/financial filters. Driver details now separate Journey EGP earnings/payments/outstanding obligations from the existing USD account. No schema, dependencies, commercial journey configuration, lifecycle rules or settlement actions changed.

## 3. Navigation before and after

Before: Content Management → Journeys → Transportation → Support → Marketing Settings → Settings. Catalogue was under Content Management; drivers under Transportation; guides under Journeys.

After:

- Dashboard remains the primary ungrouped landing page.
- Journeys: Journey Catalogue, Journey Bookings, Departures, Customer Reviews, Pricing Settings.
- Transportation: Transfer Bookings, Transportation Settings.
- Service Providers: Drivers, Tour Guides.
- Content Management: Website Content, FAQs, FAQ Categories, Destinations, Interests.
- Support: Messages.
- Marketing: Website Analytics, Google Analytics Settings, Pixel Settings, Newsletter Subscribers.
- Settings: Site Settings, Permissions.

Existing discovery, access policies, navigation badges and hidden-resource conventions remain. Blogs/categories and low-level CMS routes remain registered with their accepted visibility behavior. All **126 non-vendor routes** are identical before and after; no resource duplicated. Existing role permission catalogs were not changed.

## 4. Dashboard structure

1. OperationalOverview: four resource-authorized actionable indicators.
2. UpcomingDepartures: five records per page, today's and tomorrow's non-cancelled departures, direct Workspace links and complete-list link.
3. FinancialOverview: four monetary indicators in a responsive two-column layout, USD first and EGP second, each independently authorized.
4. ReconciliationOverview: completed departures requiring reconciliation, separate from the monetary cards with the same authorization and filtered destination.
5. DashboardStatsOverview: original Support Messages and Visits Today, including honest analytics-unavailable state.

Ordinary Filament components and theme retained. Long titles and driver names wrap/limit to fit the laptop table; less frequently used booking count, vehicle and guide columns are available through Filament's column manager.

## 5. Exact indicator definitions and scopes

| Indicator | Definition | Destination |
| --- | --- | --- |
| Bookings awaiting confirmation | Non-deleted Journey bookings in Pending or InReview, all travel dates | Booking `pending_confirmation` filter |
| Confirmed bookings awaiting departure | Confirmed, non-deleted, unassigned bookings with recorded Private/Group type and party within that type's authoritative min/max; includes overdue dates | Booking `awaiting_departure` filter |
| Today's departures | Non-cancelled departures on the application's current calendar date; completed operations included and their count explicitly described | Departure `today` filter |
| Departures requiring preparation | All dates, excluding completed/cancelled; existing readiness service reports at least one gap | Departure `preparation` filter |
| Outstanding Journey customer balances — USD | Confirmed/completed, non-deleted bookings with final agreed amount; sum existing per-booking clamped outstanding after all collections; unconfirmed/cancelled excluded; unknown agreements excluded with explicit count | Booking `outstanding_customers` filter, only positive balances |
| Company receivables from drivers — USD | Existing DriverLedger company receivable across Journeys + Transfers: actual receiving-driver collections less net handovers, driver-funded refunds and recorded USD offsets | Existing Driver roster, detail and monthly statements |
| Earned Journey transportation payable — EGP | Existing DriverLedger earnings frozen at completed departures, less recorded EGP payments, attributed to completed_driver_id; future agreements excluded | Existing Driver roster, detail and statements |
| Journey guide fees payable — EGP | Applicable guide service, assigned guide, agreed fee, non-cancelled and not paid; includes pre-completion agreements as permitted by existing guide-payment rules | Departure `unpaid_guides` filter |
| Completed departures requiring reconciliation | Completed departures with any applicable reconciliation line still missing/pending | Departure `reconciliation` filter |
| Support Messages | Existing non-trashed support inbox, new count described | Existing Messages resource |
| Visits Today | Existing GA4 reporting service, with unavailable state when no reliable result | Existing Website Analytics page |

Business dates follow `config('app.timezone')`, currently UTC. During verification the application date was 2026-12-07 while the client date was 2026-12-08 in Africa/Cairo. This is an existing timezone difference, not a change or a frozen/fabricated date. No global timezone changed. The new table and date description use translated dates.

## 6. Authoritative services and calculation sources

- JourneyBookingStatus and JourneyBookingType supply lifecycle and party bounds; assignment eligibility mirrors AssignBookingToDeparture with commercial confirmation for this planning queue.
- JourneyOperationalQueries is the shared dashboard/list query representation. Derived matching uses existing services, never page-only collection filtering.
- JourneyDepartureReadiness, through JourneyDepartureWorkspace, owns preparation gaps. Unknown actual expenses do not create a readiness blocker.
- JourneyDepartureReconciliation, through the existing workspace, owns expense completeness and preserves frozen estimates, pending, missing, incurred zero and not-incurred states.
- JourneyBooking::outstandingCustomerAmount owns customer balance arithmetic. Unknown final agreement is not replaced with a quotation/zero.
- DriverLedger owns cash custody, historical receipt/earning attribution, USD transfer obligations and separate EGP Journey obligations. Explicit null-driver aggregate scopes reuse its existing queries; no second ledger engine introduced.
- JourneyDeparture::requiresGuideService and agreedOperationalFeesEgp, with existing RecordTourGuidePayment eligibility, supply guide obligations. No new guide earning date introduced.
- Money/Egp and BCMath preserve decimal arithmetic; no authoritative aggregate uses floating-point arithmetic.

Request-scoped JourneyDashboardFinancials shares read results and memoizes the driver's ledger behind backend policies. Relevant saved/deleted/restored model events invalidate both Batch 4 memos so same-request action rerenders use current records; regression cases cover assignment and collection refresh. Existing Batch 3 workspace memo/fingerprint behavior is preserved. No persisted balances, flags or caches were added.

## 7. Count-to-filter verification

Actual browser clicks before new current-day fixtures: pending **7→7**, awaiting **2→2**, today **1→1**, preparation **7→7**. Corresponding active filter labels were observed.

After representative synthetic fixtures: awaiting **3→3**, today **2→2** (one completed), preparation **8→8**. Overdue `B4-OVERDUE` appeared in the awaiting list. Pending remained 7. Financial links opened 9 outstanding-customer records, 1 guide obligation and 2 completed operations requiring reconciliation.

A final actual-browser pass also verified B4-FULLY-PAID (USD 80 agreed/collected, USD 0 outstanding) is excluded from the outstanding list, and cancelled booking/departure records remain accessible in full lists while excluded from active dashboard queues. Totals remained unchanged.

Automated tests cover matching record sets, ineligible/assigned/cancelled/completed exclusions, current-date boundaries, tomorrow selection, missing-expense/readiness separation, positive-balance selection and pagination beyond the first page.

## 8. Booking list improvements

Added pending-confirmation, awaiting-departure, overdue-unassigned and operational-travel-date filters. Financial readers also have an outstanding-customer filter using the same aggregate's record IDs. Existing filters/actions, quotation, confirmation, financial columns and default newest-request ordering remain. Awaiting assignment is derived and never forced as the default.

## 9. Departure list improvements

Added today, preparation, unresolved-expense, completed-reconciliation and applicable-unpaid-guide filters. Upcoming now excludes completed/cancelled operations. Existing status, journey and review filters remain. Guide applicability and authorized unresolved-line counts are visible; participating booking count excludes cancelled/nonparticipating parties using eligibleBookings. Preparation labels/colors remain delegated to the existing workspace. No duplicate detail page.

## 10. Driver financial visibility

The existing USD summary now explicitly states that cash covers Journeys + Transfers and compensation covers Transfers only. Existing cash, handovers, USD payable, net balance and commissions remain; paid transfer commission is shown as well. A separate EGP section displays Journey transportation earned, paid and outstanding, excluding future agreements. Existing statement/history tabs and actions remain, with no duplicate handover/payment implementation.

Browser example, synthetic Driver 2: EGP **11,500 earned / 9,000 paid / 2,500 outstanding**, alongside its USD account. Company-wide Journey ledger: EGP **20,000 earned − 17,500 paid = 2,500 outstanding**. Custody: USD **250 collected − 100 handed over = 150**. Independently queried customer SQL aggregate: USD **2,976** across 10 confirmed/completed agreements, including one fully paid agreement; the matching positive-outstanding destination has 9 records.

## 11. Authorization

Resource access gates all indicators/destinations. Journey financial amounts, reconciliation counts, columns and filters require existing `journey_bookings.view_financials`; driver account/combined custody requires existing driver-statement viewing access plus Driver resource access. Existing settlement permission already governs its cross-domain balances. No new access-control policy or broad bypass introduced.

Crafted hidden financial filters do not apply restricted subsets. Backend widget mounting, financial read-model methods and existing record/statement routes enforce authorization. Operational widgets expose no financial model attributes in Livewire snapshots. Automated coverage includes a content_manager with no operational/financial permissions. Actual restricted browser account has only booking/departure/driver viewing, sees operational widgets, sees no financial section/balances/history link, and receives **403** for direct monthly-statement access. Credentials remain private and ignored.

## 12. Query and performance measurements

Disposable `vtravel_testing` fixtures; one mutation test process at a time. Each dataset contains 120 or 240 departures with corresponding bookings, one shared journey and driver. Measures are individual Livewire renders in a warm test process, not browser network latency or production capacity claims.

| Surface | Queries at 120 | Queries at 240 | Latest measured ms at 120 / 240 |
| --- | ---: | ---: | ---: |
| Operational widget | 16 | 20 | 62 / 115 |
| Upcoming table | 5 | 5 | 27 / 21 |
| Financial widget | 31 | 38 | 100 / 189 |
| Departure list | 8 | 7 | 52 / 49 |
| Booking list | 7 | 7 | 42 / 43 |
| Driver detail | 16 | 16 | 25 / 24 |
| Complete Dashboard render, lazy loading disabled | 53 | 65 | 193 / 334 |

The complete Dashboard Livewire render includes all four widget sections, explicitly asserted, with lazy loading disabled and external analytics faked unavailable. It uses **53 / 65** database queries at these dataset sizes. Individual-widget results have different warm state and should not be added as though they were one HTTP request. Because Filament normally mounts widgets lazily in separate requests, these server-side render figures are not a measurement of complete browser network latency or the sum of actual browser request queries.

**Scaling limitation:** readiness/reconciliation and customer/guide totals scan the relevant dataset in chunks of 100 to reuse authoritative calculations, retaining matching ID arrays and workspace memo data. Query count grows by chunk; CPU/ID/memo memory grow with records. SQL pagination is applied after deriving the complete matching IDs, so page totals remain correct. This is measured at 240, not validated for tens of thousands of records. It avoids a duplicated SQL financial/readiness implementation, but is not constant-time or constant-memory. Future optimization should retain service parity; no speculative schema/cache was introduced.

## 13. English and Arabic browser verification

Actual Chrome local admin verification, 1458px-wide laptop viewport, preserved Filament dark/Amber identity. Both dashboard languages, localized dates/titles, RTL placement, currency boundaries, ready/unready/completed rows, current/tomorrow selection, active filters, financial destinations and restricted-role behavior observed. Final driver currency/paid-field presentation rechecked in both languages. Empty upcoming state and content-manager visibility verified by automated tests, not represented as browser evidence.

Synthetic fixture scope: reused `synthetic-guide-absent` and existing synthetic driver 2; added B4-READY-TODAY (departure 10), B4-UNREADY-TOMORROW (11), B4-EARNED-YESTERDAY (12), and B4-OVERDUE booking. Added only missing paid/cancelled scenarios afterward: B4-FULLY-PAID booking 17 (company receipt via RecordJourneyCustomerCollection; joined departure 10, now 8 passengers), B4-CANCELLED-BOOK booking 18 (CancelJourneyBooking), and B4-CANCELLED departure 13 (existing factory state). Yesterday's departure completed with CompleteJourneyDeparture. Persistent usability database has no volume-test dataset. Commercial journeys were not modified. Owner usability session restored after restricted-role verification.

## 14. Screenshot index

All local and ignored under `docs/usability-testing/screenshots/`:

| File | Evidence |
| --- | --- |
| b4-dashboard-en.jpg | Final full dashboard, financial/support sections and English navigation |
| b4-dashboard-ar.jpg | Final Arabic RTL dashboard and navigation |
| b4-booking-pending-filter.jpg | Actual pending 7-record destination |
| b4-booking-awaiting-filter.jpg | Original awaiting 2-record destination before B4 overdue fixture |
| b4-departures-today.jpg | Original one-completed-departure today filter before B4 ready fixture |
| b4-departures-preparation.jpg | Original seven-record preparation filter before B4 tomorrow fixture |
| b4-customer-balances-filter.jpg | Nine outstanding-customer records after fixtures |
| b4-reconciliation-filter.jpg | Two completed operations needing reconciliation |
| b4-driver-financial-overview.jpg | Final USD and separate EGP driver financial overview |
| b4-driver-financial-ar.jpg | Arabic driver financial overview |
| b4-restricted-dashboard.jpg | Restricted operational administrator, no financial sections |
| b4-fully-paid-booking.jpg | USD 80 agreed and collected, zero outstanding, Paid in full |
| b4-cancelled-booking.jpg | Cancelled synthetic booking remains accessible |
| b4-cancelled-departure.jpg | Cancelled synthetic departure remains accessible outside active queues |

Screenshots intentionally distinguish the original and post-fixture counts. None is fabricated or a PHP-render substitute.

## 15. Exact automated results

Completed verification runs. Targeted scopes overlap and must not be added together as distinct cases:

| Check | Result | Assertions | Duration |
| --- | --- | ---: | --- |
| Final focused new tests, including same-request refresh and complete-dashboard performance | 19 passed, 0 failed, 0 skipped | 251 | 11.55s |
| Updated localization/navigation file | 2 passed, 0 failed, 0 skipped | 112 | 0.34s |
| Relevant Journey tests | 573 passed, 0 failed, 0 skipped | 3,414 | 167.79s |
| Relevant Admin tests | 164 passed, 0 failed, 0 skipped | 613 | 27.58s |
| Transportation tests | 241 passed, 0 failed, 0 skipped | 963 | 31.39s |
| Affected financial tests | 84 passed, 0 failed, 0 skipped | 468 | 16.52s |
| Final full backend suite | **2,258 passed, 8 known failures, 0 skipped** | **14,120** | **374.68s** |
| Dedicated concurrency suite | **7 passed, 0 failed, 0 skipped** | **35** | **63.26s** |
| Final Pint | **passed** (`{"tool":"pint","result":"passed"}`) | — | — |

Commands/scopes executed sequentially for mutation runs:

- `php artisan test --compact tests/Feature/Batch4OperationsTest.php tests/Feature/Batch4FinancialOverviewTest.php tests/Feature/Batch4NavigationTest.php tests/Feature/Batch4PerformanceTest.php`
- `php artisan test --compact tests/Feature/Journeys`
- `php artisan test --compact tests/Feature/Admin`
- `php artisan test --compact tests/Feature/Transportation`
- `php artisan test --compact tests/Feature/Journeys/JourneyBookingFinanceTest.php tests/Feature/Journeys/JourneyOperationalFinanceTest.php tests/Feature/Journeys/JourneyFinancialIntegrityAuditTest.php tests/Feature/Journeys/JourneyDepartureFinancialPermissionTest.php tests/Feature/DriverPeriodLockTest.php`
- `php artisan test --compact` (final run after the same-request invalidation correction).
- `DB_DATABASE=vtravel_financial_fixes_20261125 php artisan test --compact tests/Feature/FinancialIntegrityConcurrencyTest.php`
- `vendor/bin/pint --dirty --format agent`

Known accepted baseline: seven dedicated-database guards fail in the ordinary full suite, plus Cms\Phase4FinalQaTest's unrelated hardcoded CMS-page list. Do not change or weaken these tests. The standalone dedicated concurrency run is required to distinguish its environment guards from regressions. Development/bootstrap errors encountered while writing tests were corrected; details are in the progress document, not concealed as test passes.

## 16. Affected files

- `app/Filament/Pages/Dashboard.php`
- `app/Filament/Pages/JourneyPricingSettingsPage.php`
- `app/Filament/Pages/WebsiteAnalyticsReportPage.php`
- `app/Filament/Resources/DriverResource.php`
- `app/Filament/Resources/JourneyBookingResource.php`
- `app/Filament/Resources/JourneyDepartureResource.php`
- `app/Filament/Resources/JourneyResource.php`
- `app/Filament/Resources/JourneyReviewResource.php`
- `app/Filament/Resources/TourGuideResource.php`
- `app/Filament/Widgets/DashboardStatsOverview.php`
- `app/Filament/Widgets/FinancialOverview.php`
- `app/Filament/Widgets/OperationalOverview.php`
- `app/Filament/Widgets/UpcomingDepartures.php`
- `app/Providers/AppServiceProvider.php`
- `app/Providers/Filament/AdminPanelProvider.php`
- `app/Services/Journeys/JourneyDashboardFinancials.php`
- `app/Services/Journeys/JourneyOperationalQueries.php`
- `app/Services/Transportation/DriverLedger.php`
- `resources/lang/ar/admin.php`
- `resources/lang/ar/operations.php`
- `resources/lang/en/admin.php`
- `resources/lang/en/operations.php`
- `tests/Feature/Admin/AdminNavigationTest.php`
- `tests/Feature/Admin/DashboardTest.php`
- `tests/Feature/Batch4FinancialOverviewTest.php`
- `tests/Feature/Batch4NavigationTest.php`
- `tests/Feature/Batch4OperationsTest.php`
- `tests/Feature/Batch4PerformanceTest.php`

Local evidence additionally includes this report, BATCH_4_PROGRESS.md and the screenshots above. No AI configuration, dependency file, migration or .gitignore changed.

## 17. Remaining limitations

- Linear full-dataset derivation and retained ID/memo arrays as measured above.
- Complete-dashboard server render query counts are measured with lazy loading disabled; no complete browser-network timing/query-total claim is made.
- Empty states/content-manager matrix are automated evidence; no corresponding actual-browser empty/content-manager screenshot was manufactured.
- Guide payable deliberately follows existing pre-completion payment semantics; it does not impose transportation's completion-based earning policy.
- Driver company receivables remain the existing combined USD ledger, because shared handovers are not assigned to one product. No invented domain split.
- Original application UTC business dates can differ from the owner's Cairo calendar day; scope is explicit and existing configuration preserved.
- The ordinary full suite retains its 8 explicitly accepted baseline failures. All 7 dedicated concurrency cases pass on their guarded disposable database; the unrelated CMS assertion remains unchanged.

## 18. Outstanding carried-forward verification

Batch 5 still owns real concurrent customer collection, public frontend/customer-facing booking integration, and final end-to-end operational acceptance. Existing seven concurrency cases are not concurrent customer-collection evidence. Guide payment after operational completion remains verified and closed; no new regression reopens it. Preserve other release prerequisites in accepted stabilization reports. Batch 5 has not begun.

## 19. Git and environment status

The local checkpoint is on `admin-usability-batch-4`, directly after the original checkpoint parent. The authorized checkpoint includes all Batch 4 source, tests, translations and only these two force-added documents: BATCH_4_REPORT.md and BATCH_4_PROGRESS.md. Screenshots, credentials, environment files and LOCAL_ACCESS.md are excluded. No upstream/push/merge/deployment exists. `/docs/` and local credential files remain ignored; progress/report/screenshots exist locally. `LOCAL_ACCESS.md` remains outside version control. Active local app remains on `vtravel_usability_20261207`; automated tests use disposable `vtravel_testing`, dedicated concurrency uses only `vtravel_financial_fixes_20261125` after its explicit safeguard. No writes to development database `vtravel` or production. Final checks: no active mutation test process remains; branch has no upstream. The local checkpoint contains 29 implementation/test/translation files plus the report and progress record. Screenshots and local access/environment files remain ignored and excluded. The checkpoint hash and clean post-commit Git status are reported in the owner handover. `git diff --check` and final Pint pass.


## 20. Final owner corrections and authorized checkpoint

The owner accepted the implementation subject to these presentation corrections, now verified:

1. Exact receivables labels: **Company receivables from drivers — USD** / **مستحقات الشركة لدى السائقين — دولار**. The accurate subtitle is unchanged. The value remains DriverLedger::companyReceivable: driver-received collections less handovers, driver-funded refunds and net recorded USD offsets. Recorded offsets concern USD Transfer commissions, never EGP provider obligations; no calculation or settlement rule changed.
2. FinancialOverview now presents the four monetary indicators in the requested order: customer USD balances, company USD receivables from drivers, earned Journey transportation EGP payable, applicable guide EGP payable. Its native Filament grid is one column in narrow containers and two columns from `@lg`. Completed-departure reconciliation moved into its own ReconciliationOverview widget, after the monetary section and before support/analytics. Its source query, authorization and destination are unchanged. The new widget file is an additional affected file beyond section 16's original inventory.
3. The departure table's default visible columns are reference, localized journey, date, status, passengers, driver and readiness. Vehicle, participating booking count, applicable guide, unresolved expense count and review marker remain available through the native column chooser, initially hidden. All filters/actions remain. Long references retain their complete copyable value and tooltip; the journey slug remains available as a tooltip and searchable rather than occupying extra row height. Existing saved column preferences are preserved; the verification account used the chooser's Reset/Apply controls to inspect new defaults.

### Focused verification after the final presentation diff

`php artisan test --compact tests/Feature/Batch4FinancialOverviewTest.php tests/Feature/Batch4OperationsTest.php tests/Feature/Batch4NavigationTest.php tests/Feature/Batch4PerformanceTest.php tests/Feature/Admin/DashboardTest.php tests/Feature/Admin/AdminNavigationTest.php`: **47 passed, 0 failed, 0 skipped, 399 assertions**, **15.59s**.

Coverage includes the exact EN/AR labels, currency order, two-column grid configuration, separate reconciliation, operational/driver-only reconciliation refusal, preserved default/secondary table columns, navigation and the existing operational/financial calculation parity cases. Initial focused pass before the final tooltip density adjustment: **46 passed, 349 assertions**, 15.96s. Final Pint: **passed**. `git diff --check`: **passed**. Mechanical UI detector: `[]`.

No full backend or dedicated concurrency rerun was performed for these corrections: the final diff is presentation-only, and the earlier complete verification remains preserved in section 15. Comparison with the pre-correction diff confirmed inherited domain changes were untouched. DriverLedger, query/read-model services, lifecycle actions and monetary arithmetic did not change in this owner-correction pass.

The performance test retained complete-dashboard query counts **53 at 120 departures / 65 at 240**, with 205ms/340ms in this focused run. The monetary widget alone now measures 20/22 queries because reconciliation renders separately. These remain server-side test render measurements, not browser-network timings or production-scale guarantees.

### Updated actual browser evidence

English and Arabic laptop views were verified in Chrome at 1458px width. The four money cards appear as two rows of two, with reconciliation in a separate section. Correct receivables label/subtitle and unchanged values observed. Both departure-language views display readiness and row actions inside the visible table width; secondary columns remain in the chooser. No persistent domain records were modified for these presentation checks. The UTC clock naturally advanced to December 8: today now shows one departure, while previous screenshots remain valid historical evidence of December 7.

New screenshots, all excluded from Git, preserving every earlier screenshot:

- `screenshots/b4-owner-dashboard-en.jpg`
- `screenshots/b4-owner-dashboard-ar.jpg`
- `screenshots/b4-owner-departures-en.jpg`
- `screenshots/b4-owner-departures-ar.jpg`

### Checkpoint scope and retained limitations

The local Batch 4 checkpoint is on `admin-usability-batch-4`, directly parented by `334cbd622c8fe926c4e3d5522b175a824386f021`. Source, related tests/translations and this report/progress record are included. Only the two requested ignored Markdown documents are force-added. Screenshots, credentials, environment files and LOCAL_ACCESS.md are excluded. The commit hash is supplied in the final owner handover rather than embedding a self-referential commit hash here.

All five acceptance limitations remain: linear derived-state dataset scanning/retained ID and memo memory; UTC versus Africa/Cairo business-date differences; real concurrent customer collection outstanding; public frontend verification outstanding; final operational end-to-end acceptance outstanding. The existing 7 concurrency cases are not concurrent customer-collection evidence. No development-database or production access/mutation, push, merge, deployment or Batch 5 work was performed. Stop after the verified local checkpoint.
