# TheVTravel — Admin Usability Batch 1: Functional Blockers

**Branch** `admin-usability-batch-1`, cut from the accepted Core checkpoint `946bbb2`.
**Date** 2026-12-07. **Not committed, not pushed, not merged, not deployed.**

Scope delivered: **F1, F2+F3, F4, F17, F18, F27**. No other usability batch was
started. Navigation, the dashboard and the departure workspace are untouched.
The business model, pricing, currency boundaries and financial ownership are
unchanged. `vtravel` was not read or written. Production was not accessed.

---

## 1. F1 — Missing finance permissions

### Verified root cause

Not what the audit assumed. Both permissions **are** declared in
`RolesPermissionsSeeder`, added in the Journey Core commit `946bbb2`
(`git log -S` confirms). The defect is the **delivery mechanism**:

- the permission catalogue was written **only** by a seeder;
- `composer setup` and every deployment run `php artisan migrate --force` and
  **never** `db:seed`;
- so a permission added to the seeder reached a *fresh* install and no
  *existing* one. No migration has ever seeded permissions.

Every database created before `946bbb2` — including `vtravel_usability_20261207`,
a copy of `vtravel` — therefore ran all 101 migrations and never received
`journey_departures.record_expenses` or `journey_bookings.pay_driver`.
`JourneyDeparturePolicy` asks for both; `Admin::holdsPermission()` answers
`false` for a name that does not exist; the two actions they guard rendered
for nobody at all, **super admin included**, and nothing anywhere said why.

### Correction

| File | What it does |
| --- | --- |
| `app/Support/Authorization/AdminPermissions.php` *(new)* | The catalogue itself — 75 permissions with their labels, plus the two staff role baselines. Data, not a seeder. |
| `app/Support/Authorization/AdminPermissionSync.php` *(new)* | The one additive operation three callers share. |
| `database/migrations/2026_12_07_110000_sync_admin_permission_catalogue.php` *(new)* | **The upgrade mechanism.** Runs the same sync, so every deployment and `composer setup` delivers the catalogue. |
| `app/Console/Commands/SyncAdminPermissions.php` *(new)* | `php artisan permissions:sync [--dry-run]` for an operator repairing an installation without a migration. |
| `database/seeders/RolesPermissionsSeeder.php` | Catalogue removed; it now creates roles and calls the same sync. |
| `app/Models/Admin.php` | The unknown-permission path still fails closed, but logs a warning naming the permission and the remedy. |

**The upgrade is additive, by construction.**

- A permission the catalogue names is created if absent and has its labels
  refreshed if present.
- A permission the catalogue does **not** name is left alone — deleting one
  would detach it from every role holding it.
- Only `super_admin` is written to, with `givePermissionTo()`, which attaches
  only what is missing. `syncPermissions()` appears nowhere.
- Every other role is untouched: a grant an operator made on the Permissions
  page stays made, and one they deliberately withdrew is **not** handed back.
  No finance permission reaches `admin` or `content_manager`.
- `down()` is deliberately empty.
- Running it twice changes nothing the second time.

**No super-admin bypass was introduced.** `holdsPermission()` still returns
`false` for an unknown name; the gap is now reported, not concealed.

### Verified

- `permissions:sync --dry-run` on the usability database reported exactly the
  two missing names and wrote nothing.
- `migrate --force` created both and granted them to `super_admin`:
  **73 → 75**. `admin` stayed at 6 and `content_manager` at 11, neither
  holding a finance permission (checked again after all Batch 1 work:
  `super_admin` 75, `admin` 6, `content_manager` 11).
- **Browser, super admin, departure `DEP-F4SHX3C8` (status Completed):** both
  previously invisible buttons now render. Recorded an actual expense through
  the real modal (`permit_cost_per_traveler_egp`, 18,500 EGP) — reconciliation
  line "Attraction permits / 20,000.00 / 18,500.00 / −1,500.00 / Entered" —
  and recorded the transportation payment, producing
  `transportation_fee_paid_egp = 8500.00`, `transportation_fee_paid_at =
  2026-12-07 05:12:00`, after which the pay button correctly disappeared.
- **Browser, Arabic:** "تسجيل مصروف فعلي" renders on the same departure.
- **Browser, restricted role** (`content.view`, `content.update`,
  `journey_pricing.view`, `journey_departures.view`, `journey_bookings.view`):
  the same departure shows **no** financial actions at all.

---

## 2. F2 + F3 — Silent publication refusal and unreadable reasons

### Verified root cause

Reproduced in the browser before changing anything: clean page load → Publish →
Confirm → the confirmation modal **stays open**, zero `.fi-no-notification`
nodes, zero `.fi-fo-field-wrp-error-message` nodes, journey still a draft.

`JourneyPublication::assertReady()` throws
`ValidationException::withMessages(['data.status' => …])`. Thrown from a
**header action**, Filament rethrows it and the modal stays mounted: the key
`data.status` names a select inside the Publication panel on another tab,
underneath the open modal, and no notification is raised at all. The owner
sees a dialog that does nothing.

The reasons were separately unreadable. `blockers()` emitted raw column names
and locale codes. Journey 5 (`usability-test-journey`) produced **44** of
them — `short_description (en)`, `meta_title (fr)`, … — joined onto one line
by an Arabic comma.

### Correction

- **`JourneyPublication::readiness()`** is now the single implementation,
  returning groups of `heading` / `where` / `items`. `blockers()` is its
  flattening, so the panel, the refusal message and the check that permits the
  write cannot disagree.
- Groups follow the form's own structure: one per language, then journey
  details, photographs, itinerary, pricing, and activity policy. Each names
  **where to go** ("Content tab, Français").
- Items use the form's own labels (`admin.journeys.field_*`). The activity
  policy's fields are named too — "Approved cancellation / rescheduling
  policy" rather than `behavior: cancellation`.
- **A persistent readiness section** sits above the tabs on the journey edit
  screen, so it is on the screen whichever tab is open and before anything is
  pressed. It reads the **saved** record, which is what publication is decided
  on, and says so.
- **The Publish action now reports a refusal**: a persistent danger
  notification listing every group, its items and where they are. It rechecks
  against `$this->record->fresh()` at the moment of the press, so a
  configuration that went stale after the page loaded is caught.
- `assertReady()` is still the authority and still runs last, even once the
  readiness list has come back empty.
- The same notification is raised on the other publication path (Status set to
  Published and saved); `assertReady()` still throws there, rolling the save
  back inside the page's transaction.

**No requirement was weakened.** The checks themselves are unchanged apart
from how they are worded and grouped.

### Verified in the browser

| Case | Result |
| --- | --- |
| Journey 5, readiness panel | "Still missing before this journey may be published: 44", grouped by language with a *Where* line each — `b1-04-readiness-blockers.jpg` |
| Journey 5, Publish refused | Persistent danger toast "This journey was not published" listing every group — `b1-06-publish-refused-visible.jpg`; journey stays draft |
| Journey 6 (synthetic, complete) | "Everything this journey needs is in place" — `b1-05-readiness-ready.jpg` |
| Journey 6, Publish | "Published"; `status = published`, `published_at = 2026-12-07 05:42:41` |
| Arabic / RTL | Panel renders right-to-left with translated headings and *الموضع:* lines — `b1-09-readiness-arabic-rtl.jpg` |
| Restricted role | Readiness panel visible, **no Publish button** |

---

## 3. F4 — Expense identities, and the guide association

### Verified root cause

A row's `key` is its identity, and it was assigned **only on save**
(`JourneyExtras::assignMissingKeys`, called from `normalizeConfiguration`).
Both selects that point at a row — the guide service and the activity the
policy restricts — offer rows **by key** and skip a row that has none. So an
expense the owner had just typed could not be associated with anything: they
had to save, wait for the form to reload, find the row again and come back.

The association also sat in the wrong place: the last field of the **collapsed**
"Availability, weather and cancellation policies" section, two screens from
the costs it names and under a heading about weather.

### Correction

- `JourneyExtras::newItemKey()` is now public and is the **default** of the
  hidden `key` field in the expense repeater, so a row added gets its identity
  at once. `assignMissingKeys()` remains the backstop for rows written by a
  seeder, an import or an older payload. Rows already stored keep their key.
- The guide-service select **moved into the operating-expenses section**,
  directly under the expense table.
- **An explicit no-guide option**: "This journey runs without a tour guide",
  a choice the owner picks rather than an unlabelled blank. Normalised to
  `null` in `normalizeConfiguration()`, so absence has one spelling.
- **Localised labels**: an option now reads in the panel's language and says
  which kind the row is — "Private tour guide — Optional extra". Mandatory
  versus optional is still the row's own `kind` and is not asked twice.
- No name matching, no literal expense keys on screen, no classification
  engine. Mandatory/optional behaviour and historical references are unchanged.

### Verified in the browser (journey 8, synthetic)

1. Pressed **Add cost** → the new row immediately carried
   `item_runnrq1uiiqr` in form state, before any save.
2. Typed "Licensed tour guide", 3,000 EGP, per departure.
3. The guide select at once offered
   `["This journey runs without a tour guide", "Attraction permits — Mandatory",
   "Lunch — Mandatory", "Licensed tour guide — Mandatory"]`, and the activity
   policy select offered the same new row.
4. Selected it and saved **once**. `guide_service_item_key =
   item_runnrq1uiiqr` persisted — no save-reload-return round trip.
5. Journey 7 (optional guide) shows "Private tour guide — Optional extra";
   journey 8 before the edit showed the no-guide option selected —
   `b1-07-guide-field-with-costs.jpg`.
6. Arabic: `["هذه الرحلة تعمل بدون مرشد", "Attraction permits — إلزامي", …]`.

The three existing commercial journeys were not modified. Three complete
synthetic journeys were created on the usability database only
(`synthetic-guide-mandatory`, `synthetic-guide-optional`,
`synthetic-guide-absent`), copied from the published Luxor journey so each is
genuinely complete, each with its own expense rows.

**F5 is not in this batch** and is left to the owner's commercial
configuration and seeder work.

---

## 4. F17 — Completing a future-dated departure

### Verified root cause

Direct evidence in the usability database: departure `DEP-F4SHX3C8` had
`departure_date = 2027-01-20` and `status = completed` — **44 days before the
van is scheduled to go out**. `CompleteJourneyDeparture` checked status,
driver, agreed fee and bookings, and never the date. Completion freezes the
driver's earning, the reporting rate and the budget, and completes every
customer's service, all of it deliberately immutable afterwards.

### Correction

A server-side guard in `CompleteJourneyDeparture::handle()`, inside the
transaction and after the status checks:

```php
if ($departure->departure_date?->isAfter(today())) {
    throw JourneyDepartureException::completionBeforeDeparture($departure);
}
```

- **In the action, not on the button.** Hiding the action would leave the same
  write reachable from a crafted request.
- **Whole days**, because `departure_date` is a date. The van that goes out
  this morning is completed this evening; tomorrow's departure is refused.
  Refusing same-day completion would need a time of day the business does not
  record.
- The accepted atomic completion architecture is unchanged.
- **No cancellation, rescheduling, early-completion or accounting policy was
  invented.** The refusal names the date and says when completion becomes
  possible. A legitimate exceptional early completion is an owner decision —
  see §8.

### Verified in the browser

Created departure `DEP-VZ695QVA` (journey 1, 2027-02-10) through the admin UI,
pressed **Mark completed** → Confirm. Danger notification:

> This departure is scheduled for Feb 10, 2027 and has not taken place yet. It
> can be completed from that day onwards.

Status stayed **Planned** — `b1-08-future-completion-refused.jpg`.

---

## 5. F18 — Financial actions after operational completion

### Verified root cause

**No code change was required.** The audit's "a completed departure has no
header actions at all" was a *consequence of F1*: the actions were guarded by
the two permissions that existed in no database. The rules themselves were
already right — `recordCollection()` and `payTourGuide()` exclude only
cancellation, and `RecordJourneyCustomerCollection` guards only cancellation.

Nothing was reopened and no closed-period or immutability protection was
weakened. Regression tests were added so a future change that made completion
a settlement gate fails rather than being found on a screen.

### Verified

| Action | How |
| --- | --- |
| Remaining customer collection | **Browser.** Completed booking `JNY-WR22GV3X`: recorded $250 received by driver Mahmoud Fathy. Row 2 in `journey_customer_collections`; booking stayed Completed. |
| Actual operational expense reconciliation | **Browser.** Completed `DEP-F4SHX3C8`: 18,500 EGP recorded (§1). |
| Transportation payment | **Browser.** Same departure: 8,500 EGP recorded (§1). |
| Guide payment | **Automated.** `CompletedDepartureSettlementTest` pays a guide on a completed departure; a guide-less journey correctly has no guide obligation. Not driven in the browser — see §8. |
| Driver cash handover | **Browser.** Driver page showed company receivable **$250.00** from the completed-journey collection; recorded a $100 handover through the Cash handovers relation manager — "The cash handover has been recorded", row 1 in `driver_cash_handovers`. |

---

## 6. F27 — Local preview targeting production

### Verified root cause

`EditJourney`'s preview action built its URL from
`config('seo.public_base_url')`, which resolves from `SEO_PUBLIC_BASE_URL` —
set to `https://thevtravel.com` in both `.env` and `.env.example`, so every
developer inherits it.

That value is correct for its own purpose: sitemaps, canonicals and hreflang
must name the indexed site whatever environment generates them. A preview link
is the opposite kind of URL. It is interactive, it carries a token signed with
**this** installation's `APP_KEY` (`JourneyPreview::issue()` uses
`Crypt::encryptString`), and it names a journey that is usually unpublished.
So a local preview sent production a draft slug and a local signed token in a
query string, where production cannot decrypt it and the request is logged.

### Correction

A dedicated `config('journeys.preview_base_url')`, resolved from
`JOURNEY_PREVIEW_BASE_URL`, then `FRONTEND_URL`, then `APP_URL`. Every
environment already sets `FRONTEND_URL` to the frontend it runs against, so
**production previews keep working unchanged** and no environment branches on
`app()->environment()`. `.env.example` documents both values and the
difference between them.

`JourneyBooking`'s customer review link still uses `seo.public_base_url`,
which is correct: that link is sent to a customer and must name the real site.

### Verified

- `config('journeys.preview_base_url')` → `http://localhost:3000`;
  `config('seo.public_base_url')` → `https://thevtravel.com` (unchanged).
- **Browser, journey 8:** the preview link is
  `http://localhost:3000/en/journeys/synthetic-guide-absent?preview_token=…`,
  and **no** link on the page points at `thevtravel.com`.
- Production was not accessed at any point.

---

## 7. Automated regression results

All tests ran against **`vtravel_testing`** (`phpunit.xml`, verified), never
development and never the persistent usability database. The concurrency suite
has its own guard and ran against **`vtravel_financial_fixes_20261125`**.

### New

| File | Tests | Covers |
| --- | --- | --- |
| `tests/Feature/Admin/AdminPermissionCatalogueTest.php` | 6 | Catalogue consistency (scans 63 distinct permission names checked in `app/`), fresh install, **existing-database upgrade** preserving an operator's own grant and revocation, no finance permission to staff roles, idempotence, the command's dry run, unknown permission denied not raised |
| `tests/Feature/Journeys/JourneyPublicationReadinessTest.php` | 10 | Grouping by language, owner labels, no column names or locale codes, the panel on the screen, refused publish notified, **recheck at press time**, successful publish, refused save, preview URL |
| `tests/Feature/Journeys/JourneyGuideServiceAssociationTest.php` | 7 | Identity on Add, association before saving, mandatory / optional / absent, field placement, stored association survives a save, option labels |
| `tests/Feature/Journeys/JourneyDepartureCompletionTimingTest.php` | 5 | Future departure refused, **nothing recognised**, today allowed, past allowed, guard is in the action |
| `tests/Feature/Journeys/CompletedDepartureSettlementTest.php` | 8 | Collection, expenses, transportation payment, guide payment and driver handover after completion; nothing reopened |

### Full suite

```
Tests: 2091 passed, 8 failed (13323 assertions)  —  321s
```

**The 8 failures, named individually. None is a regression.**

| # | Test case | Why it fails |
| --- | --- | --- |
| 1 | `FinancialIntegrityConcurrencyTest::test_closure_and_backdated_posting_serialize_in_both_orders` with `['close_first', '500.00']` | Database guard |
| 2 | the same test with `['post_first', '400.00']` | Database guard |
| 3 | `FinancialIntegrityConcurrencyTest::test_two_operators_cannot_reassign_the_same_booking_twice` | Database guard |
| 4 | `FinancialIntegrityConcurrencyTest::test_competing_reassignments_cannot_overfill_the_replacement_departure` | Database guard |
| 5 | `FinancialIntegrityConcurrencyTest::test_concurrent_first_actual_recordings_cannot_replace_the_first_fx_snapshot` | Database guard |
| 6 | `FinancialIntegrityConcurrencyTest::test_two_operators_cannot_complete_the_same_departure_twice` | Database guard |
| 7 | `FinancialIntegrityConcurrencyTest::test_competing_first_assignments_cannot_overfill_a_departure` | Database guard |
| 8 | `Cms\Phase4FinalQaTest::test_fresh_seed_creates_exactly_the_defined_pages_and_sections` | **The pre-existing CMS failure**, not a new regression |

Cases 1–7 are the whole of `FinancialIntegrityConcurrencyTest`: six test
methods, one of which has two data sets. The suite refuses by its own design
to run anywhere but its disposable database
("Concurrency checks require the dedicated disposable fixes database"), so
every case of it fails on `vtravel_testing` and the count is exactly seven,
never eight. On its own database:

```
DB_DATABASE=vtravel_financial_fixes_20261125 php artisan test tests/Feature/FinancialIntegrityConcurrencyTest.php
Tests: 7 passed (35 assertions)
```

Case 8 is **the existing CMS failure** recorded at the accepted Core
checkpoint — `docs/journey-stabilization/PROGRESS.md`, outstanding
verification requirement 2: *"still failing, pre-existing and unrelated;
deliberately not corrected."* Its cause is unchanged: the test hard-codes the
nine designed page keys and the seed now also creates a `transfers` page, so
the single assertion at `Phase4FinalQaTest.php:39` reports one extra element.
Batch 1 touches no CMS file, no page definition and no seeder but
`RolesPermissionsSeeder`. Run on its own:

```
php artisan test tests/Feature/Cms/Phase4FinalQaTest.php
Tests: 1 failed, 2 passed (5 assertions)
  Failed asserting that two arrays are identical.
  +    9 => 'transfers',
```

My earlier wording — that all eight were the concurrency suite — was wrong,
and the arithmetic gave it away. This table is the corrected account.

`vendor/bin/pint --dirty --format agent` → `passed`.

### Permission synchronisation: idempotent, additive, no unauthorised grant

Each of the three properties is asserted by a test and was also checked
against the live usability database, which is a real existing installation
rather than a fresh one.

| Property | Automated proof | Live proof on `vtravel_usability_20261207` |
| --- | --- | --- |
| **Idempotent** | `test_the_sync_is_idempotent` — a second `run()` returns `['created' => [], 'granted_to_super_admin' => []]` and the permission count is unchanged | `permissions:sync --dry-run` twice in a row: *"Permission catalogue is already complete."* both times |
| **Preserves existing custom role assignments** | `test_an_existing_database_receives_the_missing_permissions_without_disturbing_other_roles` — `content_manager` is given one permission beyond its baseline and has one revoked, then the upgrade runs; its permission set is asserted **identical** afterwards, so a grant an operator made stays made and one they withdrew is not handed back | `admin` 6 permissions, `content_manager` 11 — the counts recorded before the batch |
| **Grants no unauthorised financial permission** | the same test asserts `array_intersect($held, ['journey_departures.record_expenses', 'journey_bookings.pay_driver']) === []` for both `admin` and `content_manager` | both finance permissions appear on `super_admin` only; `admin` and `content_manager` hold neither |

By construction as well as by assertion: `AdminPermissionSync` calls
`firstOrCreate` for each catalogue name and `givePermissionTo` for
`super_admin` alone. `syncPermissions()` — the one call that could remove an
operator's decision — appears nowhere in it, and no role other than
`super_admin` is ever loaded for writing.

### Existing tests changed, and why

The F17 guard made 27 call sites illegitimate: they booked a departure 21 days
ahead and completed it the same instant, which was only possible because of
the defect. They now go through one helper,
`RecordsJourneyBookings::completeDeparture()`, which moves the clock to the
departure date first — the real sequence. Two tests whose subject is a
*different* refusal (`DriverPeriodLockTest`'s closed period,
`FinancialIntegrityConcurrencyTest`'s double-completion race) were given
past-dated departures so the guard does not pre-empt what they assert. No
assertion was relaxed.

---

## 8. Outstanding verification carried forward

These are **not complete and must not be presented as complete.** They are
recorded here so they survive into the batch that can discharge them.

| # | Requirement | State | Discharged by |
| --- | --- | --- | --- |
| 1 | **Guide payment in the browser.** Recording a tour guide's fee as paid against a completed departure, driven through the actual interface | covered automatically (`CompletedDepartureSettlementTest::test_the_guide_can_be_paid_after_completion`), **not driven in the browser.** The usability database holds no departure with an assigned guide and an unpaid fee, and creating one would have meant assigning a guide to a departure of one of the three existing commercial journeys | the **final end-to-end usability verification batch** |
| 2 | **Frontend verification.** The public website against the corrected preview URL resolution and the published journey — `FINAL_CORRECTION_REPORT.md` §"Frontend verification" | **not performed.** F27 was verified to the point the backend owns: the link the admin panel emits. That the local frontend then renders the preview was not exercised, because no local frontend was running | the final end-to-end usability verification batch |
| 3 | **Concurrent customer collection.** Two operators recording a collection against the same booking at the same instant | **not performed.** `FinancialIntegrityConcurrencyTest` covers concurrent reassignment, completion, FX snapshot and assignment; a concurrent *collection* is not among them | the final end-to-end usability verification batch |
| 4 | Core checkpoint requirements 1 and 3–7 — `docs/journey-stabilization/PROGRESS.md` | unchanged by this batch, except that requirement 1's browser verification of the readiness panel and the three guide configurations **is now performed** (§2, §3 above) | staging and release preflight, as recorded there |

Requirement 2 of that checkpoint list — the CMS failure — is accounted for in
§7 above and remains deliberately uncorrected.

---

## 9. Remaining limitations

1. **Guide payment was not driven in the browser** — carried forward as
   outstanding requirement 1 in §8, together with frontend verification and
   concurrent customer collection.
2. **An exceptional early completion has no workflow.** The guard refuses a
   future-dated completion outright. If the business genuinely needs to close
   an operation before its scheduled date (a trip brought forward, a date
   recorded wrongly), that is an **owner decision** with no agreed treatment —
   it needs a policy before it needs code. Changing the departure date is the
   existing, recorded way to correct a wrong date.
3. **The readiness panel reflects the saved journey**, not unsaved form state.
   That is deliberate — publication is decided on what is stored — and the
   panel's description says so. An owner who has just typed a missing field
   sees it clear when they save.
4. **F5 is untouched**, as instructed.
5. **The readiness grouping is not a deep link.** Each group names its tab in
   words; it does not switch to it on click. A clickable jump is a Batch 2-type
   navigation change and was deliberately left out of this batch.
6. **`JourneyDepartureCosting::labelOf()` still hard-codes English** (F8). Out
   of scope for Batch 1.
7. **The usability database now holds synthetic records** created for this
   batch: journeys 6–8, departure `DEP-VZ695QVA`, collection row 2, handover
   row 1, the expense and transportation payment from F1, and a restricted
   admin `restricted@thevtravel.test`. All are prefixed or named so they are
   recognisable. The nine audit screenshots are preserved unchanged.

---

## 10. Git status and affected files

Branch `admin-usability-batch-1` at `946bbb2`, **working tree uncommitted**.
24 files changed, 622 insertions, 314 deletions, plus 10 new files.

### New

```
app/Support/Authorization/AdminPermissions.php
app/Support/Authorization/AdminPermissionSync.php
app/Console/Commands/SyncAdminPermissions.php
database/migrations/2026_12_07_110000_sync_admin_permission_catalogue.php
resources/views/filament/journeys/publication-readiness.blade.php
tests/Feature/Admin/AdminPermissionCatalogueTest.php
tests/Feature/Journeys/JourneyPublicationReadinessTest.php
tests/Feature/Journeys/JourneyGuideServiceAssociationTest.php
tests/Feature/Journeys/JourneyDepartureCompletionTimingTest.php
tests/Feature/Journeys/CompletedDepartureSettlementTest.php
```

### Modified

| File | Batch item |
| --- | --- |
| `app/Models/Admin.php` | F1 |
| `database/seeders/RolesPermissionsSeeder.php` | F1 |
| `app/Services/Journeys/JourneyPublication.php` | F2, F3 |
| `app/Filament/Resources/JourneyResource.php` | F2, F3 |
| `app/Filament/Resources/JourneyResource/Pages/EditJourney.php` | F2, F3, F27 |
| `app/Filament/Resources/JourneyResource/Schemas/JourneyPricingSection.php` | F4 |
| `app/Services/Journeys/JourneyExtras.php` | F4 |
| `app/Actions/Journeys/CompleteJourneyDeparture.php` | F17 |
| `app/Exceptions/Journeys/JourneyDepartureException.php` | F17 |
| `config/journeys.php`, `.env.example` | F27 |
| `resources/lang/en/journey_setup.php`, `resources/lang/ar/journey_setup.php` | F2, F3, F4 |
| `resources/lang/en/admin.php`, `resources/lang/ar/admin.php` | F17 |
| `tests/Feature/Journeys/Concerns/RecordsJourneyBookings.php` | F17 helper |
| `tests/Feature/DriverPeriodLockTest.php` | F17 |
| `tests/Feature/FinancialIntegrityConcurrencyTest.php` | F17 |
| `tests/Feature/Journeys/JourneyBookingFinanceTest.php` | F17 |
| `tests/Feature/Journeys/JourneyBookingLifecycleTest.php` | F17 |
| `tests/Feature/Journeys/JourneyDepartureOwnershipTest.php` | F17 |
| `tests/Feature/Journeys/JourneyFinancialIntegrityAuditTest.php` | F17 |
| `tests/Feature/Journeys/JourneyOperationalFinanceTest.php` | F17 |
| `tests/Feature/Journeys/JourneyUnifiedExpenseTest.php` | F17 |

### Screenshots

Before (from the audit, preserved):
`03-guide-service-field.jpg`, `04-publish-silent-refusal.jpg`,
`07-departure-ready.jpg`, `08-departure-arabic-rtl.jpg`.

After (this batch), in `docs/usability-testing/screenshots/`:

| File | Shows |
| --- | --- |
| `b1-04-readiness-blockers.jpg` | 44 blockers, grouped by language with *Where* lines |
| `b1-05-readiness-ready.jpg` | "Everything this journey needs is in place" |
| `b1-06-publish-refused-visible.jpg` | The refusal the owner now sees |
| `b1-07-guide-field-with-costs.jpg` | The guide association under the expense table, no-guide option |
| `b1-08-future-completion-refused.jpg` | Dated refusal; status stays Planned |
| `b1-09-readiness-arabic-rtl.jpg` | The readiness panel in Arabic, right to left |
| `b1-10-completed-booking-settlement.jpg` | Financial actions on a completed booking |

---

**Batch 1 is complete and verified. Batch 2 has not been started.**
