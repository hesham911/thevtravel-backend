# Admin Usability Batch 2 — Journey & Booking Experience

Branch `admin-usability-batch-2`, cut from the Batch 1 checkpoint `6cca80c`.
Nothing is committed: this batch is for owner review first.

Everything below was exercised on the isolated usability database
`vtravel_usability_20261207`. The development database `vtravel` was not
opened, migrated or written to. The three commercial journeys (ids 1, 2, 3)
were not edited; all journey and booking records created here are marked
`TEST ONLY`.

---

## 1. Findings addressed

| Finding | Where it showed | What it turned out to be |
| --- | --- | --- |
| **F11** Journeys appear as slugs | Booking form, departure form, departure table and filter, review resource | Every selector built its options with `pluck('slug', 'id')`. The review resource was worse: it plucked `title->en`, then `title->ar` as a fallback — and `ar` is not a journey content locale, so the fallback could never fire. |
| **F12** `Group (4–255)` | Booking type selector | 255 is the `tinyint` ceiling that `maxRequestTravelers()` validates against. It was being printed as a commercial limit. |
| **F9** "Not paid yet" | Booking confirmation modal | The modal borrowed `admin.guide_payments.not_paid_yet` for its description, and showed no price, customer or balance at all. |
| **F10** "Pending" as a column head | Booking list | The status column and the status filter were both labelled with the *name of one status* instead of "Status". Nothing on the list said what a customer had paid. |
| **P2.4** No money on the list | Booking list | Collected and outstanding existed only on the record page. |
| **F13** Arabic comma in English text | Pricing preview, `JourneyCostPricing` | `implode('، ', …)` — a literal Arabic comma — inside sentences shown in both languages. |
| **F19** Unexplained icon | Operating expense rows | The per-row translation action was an icon-only button with no label. |
| **F20** Unreadable projection | Departure merge projection | `Cannot be estimated: …` was interpolated into `:profit_before`, producing a sentence with a full stop in the middle. |
| **F22** Blank item in a list | Pricing preview blockers | An unnamed expense row contributed an empty string, leaving a separator with nothing after it. |
| **F8** English names in Arabic | Departure reconciliation | Snapshot lines stored one label string, so a line could only ever be shown in the language it was taken in. |
| **F21/F24** Untranslated field names | Departure resource, age bands | Three infolist entries used `hiddenLabel()`; age bands had no `label()`. |
| **No price while booking** | Booking creation | The form showed no figure until the record was saved, so answering "how much?" on the telephone meant creating a commercial record. |
| **Two title fields** | Journey form | The default-language title was rendered twice: once in the Content tab's English pane, once nowhere obvious. The slug was buried in "Basics". |
| **Markup, twelve at a time** | Journey pricing | Twelve party sizes had to be typed one by one. |

---

## 2. Implementation

### 2.1 Journey identity and the slug (§3)

`JourneyResource::identitySection()` is now the **first** component of the
form, above publication readiness: the default-language title, then the
slug, with helper text on each.

```php
TextInput::make('title.'.PublicLocales::default())
    ->live(onBlur: true)
    ->afterStateUpdated(function (?string $state, Get $get, Set $set, ?Journey $record): void {
        if ($record !== null || $get('slug_touched')) { return; }
        $slug = self::availableSlug((string) $state);
        if ($slug !== null) { $set('slug', $slug); }
    }),
```

Three guards, deliberately:

- `$record !== null` — **an existing journey's slug is never regenerated
  from its title**, which §3 forbids. Verified in the browser: renaming
  journey 9 to "… and Nubian Village" left the slug untouched.
- `$get('slug_touched')` — once an administrator edits the slug by hand,
  the title stops writing to it.
- `availableSlug()` returns `null` when `Str::slug()` yields nothing (an
  all-Arabic or all-punctuation title), and otherwise suffixes `-2`…`-99`
  against `Journey::withTrashed()` so a generated slug does not collide
  with a soft-deleted one.

The second title input is gone. The Content tab's default-language pane now
renders a `Placeholder` saying where the title lives. Unique-slug
validation, public routes, SEO fields and the Batch 1 publication-readiness
panel are untouched; no redirect or URL-migration policy was introduced.

### 2.2 Operating expenses (§4)

- The per-row translation action is now a labelled link — **Languages** —
  with a tooltip, not a bare icon (F19).
- Expense rows are stable opaque keys as before (`item_xxxxxxxxxxxx`); no
  classification, no literal identifier, no requirements engine was added.
- Newly added rows reach the guide and activity selectors immediately. In
  the browser, a row added and named "Tour guide fee" appeared in the guide
  selector as `Tour guide fee — Mandatory` before any save, and the activity
  selector listed all three new rows by their live names.
- The guide selector offers **every** enabled row, mandatory and optional
  alike, plus "This journey runs without a tour guide" — see §2.2a. The
  activity selector narrows to optional rows once "Customer choice" is
  chosen; that conditional behaviour is pre-existing and was preserved.

### 2.2a The three guide configurations

**Correction.** An earlier revision of this report said the guide selector
"offers only mandatory rows". That was wrong — a description error in the
report, not a defect in the code. No narrowing exists and none was ever
introduced. The sentence is withdrawn, and the behaviour it mis-described is
now pinned by sixteen tests so it cannot become true by accident.

All three approved configurations are supported and were verified:

| Configuration | How it is expressed | Verified |
| --- | --- | --- |
| **No guide** | `guide_service_item_key` is null — an option the owner picks by name, not a blank | journey 8, set through the form in the browser |
| **Mandatory guide** | the key names a row in `operating_cost_items` | journeys 6 and 9 |
| **Optional guide** | the same key names a row in `booking_options` | journey 7, and journey 9 round-tripped through the form |

The decision is carried by **one stable opaque key** plus which of the
journey's two lists that key's row is in. Nothing was added: no
classification, no name matching, no literal key, no new rule. The selector
is built by `expenseRowOptions()`, which merges the journey's saved
`budgetedItems()` (mandatory **and** optional) with the rows currently on
screen, so a row is associable the moment it is typed.

The five behaviours the correction asked to be verified:

1. **A mandatory guide is required where applicable.**
   `guideServiceApplies()` is true whatever the customer chose, and a
   departure with no agreed guide fee reports `hasUnagreedFees()`.
2. **An optional guide becomes applicable when selected.**
   `isGuideServiceOptional()` is true, and `requiresGuideService()` becomes
   true once an eligible booking carries the key among its selected options.
3. **An unselected optional guide creates no guide obligation.**
   `guideServiceApplies()` is false, `hasUnagreedFees()` is false, and the
   reconciliation emits **no guide line at all** — not a zero, not a gap.
4. **A journey without a guide remains supported.** No guide is assignable,
   no fee is owed, and none is reported missing.
5. **The guide fee is entered and counted once.**
   `JourneyDepartureReconciliation::isEnterableAsExpense()` refuses the
   guide's own key, so the amount cannot be recorded a second time through
   the expense form; and exactly one guide line is produced per departure,
   whether three bookings merged into it or one customer chose the extra.

### 2.3 Markup (§5)

A header action on the pricing preview, **Apply one markup to every party
size**, asks for one percentage and a scope:

- *Only the sizes with no markup yet* (default), or
- *All sizes, replacing the markups already there*.

The modal states its effect before it runs ("This will set 12 of 12 party
sizes."), so nothing is replaced without an explicit administrative act.
Each row stays individually editable afterwards, and the success
notification says plainly that nothing is saved until the journey is saved.

No formula, scenario or rounding rule changed. The markup is still stored
through the same normalisation (the model writes `"35.00"`, not `"35"`).

### 2.4 Pricing preview and commercial messages (§6)

- `LocalizedText::separator()` replaces the hard-coded Arabic comma (F13).
- `LocalizedText::list()` drops blanks and de-duplicates, so an unnamed row
  no longer contributes an empty item (F22); `JourneyCostPricing` names it
  "Unnamed expense" instead.
- `JourneyDepartureActions::profitSentence()` splits the projection into
  four cases: both figures, only the figure after, only the figure before,
  neither. A figure that exists is never withheld because its counterpart is
  missing, and no zero stands in for an unknown amount (F20).

No missing price is rendered as zero anywhere, and no legitimate blocker was
hidden: the preview still lists every reason a size cannot be quoted.

### 2.5 Localized labels (§7, §13)

`App\Support\Journeys\JourneyLabel` resolves a journey's display name:
current locale → `PublicLocales::default()` → first filled translation →
slug. `JourneyLabel::withSlug()` and `disambiguate()` add the slug only
where two journeys would otherwise read identically. Record IDs remain the
selection values; stored slugs, public routes and API contracts are
unchanged, and **no new public journey locale was introduced** — an Arabic
administrator reads the English title, which is the sensible fallback §7
asks for.

For F8, `JourneyDepartureCosting::snapshotLine()` now records
`label_translations` alongside the historical string, and the reconciliation
prefers the snapshot's own translations, then the historical string, then
the key. A later rename of an expense therefore cannot change what a
historical line says.

Travel dates in the quotation and the confirmation modal were formatted with
`toFormattedDateString()`, which is English whatever the locale is; they now
use `translatedFormat('M j, Y')` and read "يناير 20, 2027" in Arabic.

### 2.6 Live quotation (§8)

`JourneyBookingResource::quotationSection()` calls
`JourneyBookingPricing::quote()` with the same arguments
`CreateJourneyBooking::handle()` uses, and stores nothing. It renders four
states: **incomplete** (what is still needed), **refused** (the service's own
refusal, word for word), **on request**, and **quoted**.

The quoted panel shows the journey, the booking type, the travel date, the
party composition, a line per age band and optional extra, the total, the
adult price for that party size, the per-band policy at that price, and the
vehicle — plus a standing note that the saved booking is priced by the
backend from the same figures.

The pricing engine is not duplicated. The panel is a reader of the
authoritative service; `test_the_quoted_total_is_the_total_that_is_stored`
pins the identity.

### 2.7 Booking type and capacity (§9) — a genuine conflict, reported

Three different ceilings exist, and they are all real:

| Ceiling | Where it lives | What it means |
| --- | --- | --- |
| **12** | `JourneyCostPricing::AUTO_PRICED_MAX_PARTY` (named in this batch) | the largest party the markup table prices automatically |
| **16** | `config('journeys.party.group_max')` | the largest party the fleet can carry (minibus) |
| **255** | `maxRequestTravelers()`, a `tinyint` column | the largest party the system will *record*, priced on request |

Nothing was changed to reconcile them: the backend maximum was **not**
reduced to 16, and price-on-request behaviour is intact. Only the labels
changed, and only the 12 was given a name:

- `Private — 1 to 3 travellers, a vehicle nobody else joins`
- `Group — 4 travellers or more, sharing transportation with other bookings`
- helper: *Priced automatically for parties up to 12. The largest vehicle
  the operation runs seats 16. A larger party can still be recorded and is
  priced on request.*

**This is the conflict §9 asked to have reported, not resolved.** Whether 12
and 16 should be one number is a commercial decision for the owner.

**Owner direction, accepted.** All three values and their current business
semantics are preserved. No pricing limit and no vehicle capacity was
changed in this batch; commercial pricing configuration is to be reviewed
separately.

### 2.8 Confirmation (§10)

The modal is now headed *Record the commercial agreement* and its
description is a definition list: customer name, journey, travel date,
party, agreed price, collected so far, still outstanding — followed by
*"It does not assign a departure, a driver or a guide, and it records no
payment. Each of those is its own decision afterwards."* The submit button
reads **Record the agreement**.

The three money lines are gated on `journey_bookings.view_financials`; an
administrator without it sees the agreement without the figures. No new
lifecycle status was added, confirmation before operational preparation
still works, and the collected-money floor and quotation history are
untouched.

### 2.9 Booking list (§11)

The status column and its filter are now labelled "Status". Three columns
were added — **Agreed price**, **Collected so far**, **Still outstanding** —
plus a **Customer cash collection** badge (Unpaid / Part paid / Paid in
full). They read the existing derived values `collectedAmount()` and
`outstandingCustomerAmount()`; nothing new is stored. The agreed-price
column distinguishes an agreed figure from a calculated one, and a booking
priced on request shows no amount rather than a zero.

All of it is gated on `journey_bookings.view_financials`, and the query
eager-loads `customerCollections`, so the summary costs no query per row —
asserted by `test_the_financial_columns_add_no_query_per_row`.

### 2.10 Collection dialog (§12)

Not redesigned — no usability defect was demonstrated, and the audit
evaluated it positively. It was checked for coherence with the new panels
and is coherent: it opens on the same three figures (agreed, collected,
outstanding) that the confirmation modal and the list now show. Partial
payments, the company/driver distinction, the outstanding-balance
validation, idempotency keys, the receiving driver's identity, currency
separation and the authorization checks are all as they were.

---

## 3. Affected files

**New**

- `app/Support/Journeys/JourneyLabel.php`
- `app/Support/Localization/LocalizedText.php`
- `resources/views/filament/journeys/booking-quotation.blade.php`
- `tests/Feature/Journeys/JourneyGuideServiceConfigurationsTest.php`
- five further test files (all listed in §5)

**Modified**

- `app/Filament/Resources/JourneyResource.php`
- `app/Filament/Resources/JourneyResource/Schemas/JourneyPricingSection.php`
- `app/Filament/Resources/JourneyResource/Schemas/JourneyTextFields.php`
- `app/Filament/Resources/JourneyBookingResource.php`
- `app/Filament/Resources/JourneyBookingResource/Actions/JourneyBookingActions.php`
- `app/Filament/Resources/JourneyDepartureResource.php`
- `app/Filament/Resources/JourneyDepartureResource/Actions/JourneyDepartureActions.php`
- `app/Filament/Resources/JourneyReviewResource.php`
- `app/Services/Journeys/JourneyCostPricing.php`
- `app/Services/Journeys/JourneyBookingPricing.php`
- `app/Services/Journeys/JourneyCatalogue.php`
- `app/Services/Journeys/JourneyDepartureCosting.php`
- `app/Services/Journeys/JourneyDepartureReconciliation.php`
- `app/DTOs/Journeys/JourneyPriceQuote.php`
- `app/Enums/AgeBand.php`
- `app/Http/Resources/Api/Public/Journeys/JourneyDetailResource.php`
- `resources/views/filament/journeys/pricing-preview.blade.php`
- `resources/lang/{en,ar}/admin.php`, `resources/lang/{en,ar}/journey_setup.php`
- `tests/Feature/Journeys/JourneyAdminTest.php`
- `tests/Feature/JourneyOwnerPricingTest.php` (one stale label assertion)

No production code changed for the guide-selector correction: the
implementation already supported all three configurations. What changed is
this report and the regression coverage that now holds the behaviour open.

No migration was written. No dependency changed.

---

## 4. Browser verification

Local styled dashboard at `admin.thevtravel-backend.test`, signed in as the
dedicated usability account, active database confirmed as
`vtravel_usability_20261207` before each mutation (`SELECT DATABASE()`).

| § 14 step | Result | Evidence |
| --- | --- | --- |
| 1. Create a synthetic journey | Journey 9, `TEST ONLY Batch 2 Aswan Sunset Felucca`, created from the identity panel alone | `b2-01` |
| 2. Title and slug | Typing the title generated `test-only-batch-2-aswan-sunset-felucca`; renaming the saved journey left the slug unchanged; the Content tab shows a pointer instead of a second input | `b2-01`, `b2-02` |
| 3. Expense items | Three rows added: guide fee 800 (per departure), entrance tickets 300 (per traveller), camel ride 250 (optional, $15 customer charge) | `b2-03`, `b2-03b` |
| 4. Guide and activity | Both selectors offered the new rows by name before any save; the activity policy was pointed at the camel ride | `b2-04` |
| 5. One markup across sizes | 35% applied to 12 of 12; notification: *"Applied 35% to 12 party sizes. Nothing is saved until you save the journey."* | `b2-05`, `b2-06` |
| 6. Individual override | Twelve travellers set to 20%; stored markups read `1–11 = 35.00, 12 = 20.00` | `b2-07`, DB check |
| 7. Pricing preview | Every size "Available", cost EGP, cost per traveller, markup, selling price, profit | `b2-07`, `b2-07b` |
| 8. Publication readiness | Panel preserved; "Still missing before this journey may be published: 44" | `b2-08` |
| 9. Private booking | `JNY-GEDPYGKE`, 2 adults + 1 child aged 7 | `b2-12` |
| 10. Group booking | `JNY-DAHRHE98`, 5 adults, microbus | `b2-13` |
| 11. Live quotation | Private: adult $156.00 ×2, child (age 7) $78.00, total **$390.00**. Group: adult $123.00 ×5 … total **$670.00** | `b2-12`, `b2-13` |
| 12. Quoted vs stored | `original_price_amount` = `390.00` and `670.00` — identical to the quotations | DB check |
| 13. Confirmation modal | Customer, journey, date, party, agreed $670.00, collected $0.00, outstanding $670.00, and what confirmation does *not* do | `b2-14` |
| 14. Confirm with no resources | Status → Confirmed with `journey_departure_id` null, no driver, no guide | `b2-14` and the record page |
| 15. Partial payment | $200.00 recorded against `JNY-DAHRHE98`, reference `TEST-ONLY-B2-DEPOSIT` | `b2-15` |
| 16. List totals | Agreed $670.00 · Collected $200.00 · Outstanding $470.00 · **Part paid** | `b2-16`, `b2-17` |

**Guide selector (the Batch 2 correction).** Verified in the browser, on the
usability database, synthetic journeys only.

| Journey | Selector offered | Saved result |
| --- | --- | --- |
| 7 `synthetic-guide-optional` | *without a tour guide* · Attraction permits — Mandatory · Lunch — Mandatory · **Private tour guide — Optional extra** (selected) | optional guide (`b2-23`) |
| 9 `test-only-batch-2-…` | *without a tour guide* · Tour guide fee — Mandatory · Entrance tickets — Mandatory · **Camel ride at sunset — Optional extra** | both kinds offered together on a journey built through the form in this batch |
| 9, round trip | guide switched to the optional row, saved, then switched back | after the save: `has = true`, `optional = true`, `applies([]) = false`, `applies([key]) = true`; restored to the mandatory row afterwards (`b2-24`) |
| 8 `synthetic-guide-absent` | *This journey runs without a tour guide* chosen and saved | `guide_service_item_key = null`, `has = false`, `applies = false` (`b2-25`) |

Option lists were read from the live DOM (`form.guide_service_item_key`), not
inferred. No commercial journey was opened.

**Arabic pass.** Repeated in Arabic: the booking list (`b2-18`) with
`حالة الحجز`, `السعر المتفق عليه`, `المُحصَّل حتى الآن`, `المتبقي` and the
`مدفوع جزئيًا` badge; the confirmation modal (`b2-19`); the live quotation
(`b2-20`) with `جماعي`, `مارس 5, 2027` and the per-band policy line; the
journey identity panel (`b2-21`); and the markup dialog over the pricing
preview (`b2-22`). RTL is correct throughout and monetary amounts stay LTR.

**Before/after.** The audit's own captures are the "before":
`05-confirm-booking-modal.jpg` for F9, `09-bookings-arabic.jpg` for F10 and
the Arabic list, `03-guide-service-field.jpg` for the expense rows. The
`b2-*` captures are the "after". All are in
`docs/usability-testing/screenshots/`.

**One defect found and fixed during the walkthrough.** The Arabic
confirmation modal printed "Jan 20, 2027". Cause: `toFormattedDateString()`
is locale-independent. Fixed in both the quotation and the confirmation, and
covered by two new tests. A second, cosmetic one: the quotation's two-column
summary let a long journey title run into the next column's label; the
summary now uses `min-w-0` / `break-words`.

---

## 5. Automated verification

Run strictly one process at a time. No two mutating test processes shared a
database at any point in this batch.

**Focused tests** (the five Batch 2 files, plus both guide-service files):

```
php artisan test --compact \
  tests/Feature/Journeys/JourneyGuideServiceConfigurationsTest.php \
  tests/Feature/Journeys/JourneyGuideServiceAssociationTest.php \
  tests/Feature/Journeys/JourneyIdentityAndSlugTest.php \
  tests/Feature/Journeys/JourneyMarkupBulkApplyTest.php \
  tests/Feature/Journeys/AdminBookingLiveQuotationTest.php \
  tests/Feature/Journeys/AdminBookingConfirmationAndListTest.php \
  tests/Feature/Journeys/AdminJourneyLabelsAndLocalizationTest.php

  Tests:  83 passed, 0 failed, 0 skipped (331 assertions)
```

| File | Passed | Assertions |
| --- | --- | --- |
| `JourneyGuideServiceConfigurationsTest` (new) | 16 | 36 |
| `JourneyGuideServiceAssociationTest` | 7 | 31 |
| `JourneyIdentityAndSlugTest` | 11 | 52 |
| `JourneyMarkupBulkApplyTest` | 8 | 97 |
| `AdminBookingLiveQuotationTest` | 11 | 37 |
| `AdminBookingConfirmationAndListTest` | 13 | 39 |
| `AdminJourneyLabelsAndLocalizationTest` | 17 | 34 |

**Full backend regression suite**, against `vtravel_testing`:

```
php artisan test --compact

  Tests:    8 failed, 2167 passed, 0 skipped (13620 assertions)
  Duration: 319.11s
```

The eight failures, each accounted for and **none a new regression**:

| Count | Test | Why |
| --- | --- | --- |
| 7 | `FinancialIntegrityConcurrencyTest` | environment-gated: the suite refuses to run outside its dedicated disposable database, so it fails by design in a `vtravel_testing` run. Run separately below, where all seven pass. |
| 1 | `Cms\Phase4FinalQaTest > fresh seed creates exactly…` | pre-existing at the Core checkpoint: the assertion hard-codes nine page keys while the seed now creates ten (`transfers`). Batch 2 touched no CMS file, page definition or seeder. |

**Dedicated financial concurrency suite**, against its authorized disposable
database, as the only process running:

```
DB_DATABASE=vtravel_financial_fixes_20261125 \
  php artisan test --compact tests/Feature/FinancialIntegrityConcurrencyTest.php

  Tests:  7 passed, 0 failed, 0 skipped (35 assertions)
  Duration: 63.57s
```

These seven cover statement closure against backdated posting, departure
completion, booking assignment and reassignment, and driver cash handover.
**They are not evidence of concurrent customer collection safety** — that
remains outstanding and unproven (§7.3).

**Pint**

```
vendor/bin/pint --dirty --format agent
  {"tool":"pint","result":"passed"}
```

**One stale assertion fixed during this run.**
`JourneyOwnerPricingTest > the expense form asks not…` asserted the page
contains "Name in other languages", which was the *accessible label of the
icon button* before F19 replaced it with a visible "Languages" link. The
phrase is still the heading of the dialog that button opens, so it is no
longer in the page markup. The assertion now names the new trigger label;
the behaviour it guards is unchanged and better satisfied than before.

What the Batch 2 tests pin, against §15's list: slug generation and the
preservation of an existing published slug; stable expense identities across
reorder and rename; the conditional guide and activity selectors; bulk
markup application, scope and individual override; pricing-preview
consistency and its blocker text; the quoted total equalling the stored
total; booking type labels and the three ceilings; child pricing by band;
price-on-request shown as such rather than as zero; the confirmation
description and its financial gating; partial collection summaries on the
list; the absence of a per-row query; localized journey, expense and date
labels; the three guide configurations and the one-entry, one-count rule for
the guide fee; and the Core invariants these touch (nothing historical
changes meaning, no figure from the browser reaches the database).

**Authorization.** `test_an_administrator_without_the_financial_permission_sees_the_agreement_without_the_money`
and `test_the_financial_columns_are_hidden_without_the_permission` cover the
two new surfaces that show money. The existing
`JourneyDepartureFinancialPermissionTest` covers the merge projection and
passes, including the dispatcher who must *not* see it.

---

## 6. Remaining limitations

1. **The 12 / 16 conflict is reported, not resolved** (§2.7). It needs an
   owner decision.
2. The live quotation recalculates on blur, not on every keystroke. Typing a
   child's age and reading the panel without leaving the field shows the
   previous figure for a moment. Submitting is unaffected — Livewire syncs
   on submit — and the alternative is a request per keystroke.
3. Journey 9 remains a draft: it still has 44 readiness blockers (content in
   six locales, cover image, itinerary). Bookings were therefore taken
   against the published synthetic journey 6, not journey 9.
4. The Arabic pass covered the screens this batch changed. The departure
   workspace, dashboard and operational pages are later batches by §16.

---

## 7. Outstanding verification carried forward

Unchanged from Batch 1 and still outstanding:

1. **Guide payment in the browser** — for the final end-to-end usability
   verification batch.
2. **Frontend (public site) verification** — not exercised here. This batch
   changed no public template; `JourneyDetailResource` and
   `JourneyCatalogue` changed only in that a literal `12` became the named
   constant with the same value.
3. **Real concurrent customer collections** — still outstanding, and still
   unproven. The collection tests in this batch are sequential and are **not**
   concurrency evidence. The dedicated concurrency suite was run and all
   seven cases pass, but **none of those seven is a customer collection**:
   they cover statement closure, departure completion, booking assignment
   and reassignment, and driver cash handover. They must not be presented as
   evidence of concurrent customer collection safety.
4. **Full operational lifecycle verification** — end to end, from journey
   configuration through departure, guide and driver assignment, completion
   and settlement. Not attempted in this batch.
5. The Core checkpoint's own outstanding items 1 and 3–7, as recorded in
   `docs/journey-stabilization/PROGRESS.md`.

Known pre-existing failure, untouched by this batch: `Cms\Phase4FinalQaTest`
asserts nine page keys while the seed now creates ten (`transfers`).

---

## 8. Git

```
branch: admin-usability-batch-2
commit: the Batch 2 checkpoint, one commit
parent: 6cca80c Admin usability Batch 1: functional blockers
```

The checkpoint carries the implementation, the tests, the translations and
this report — one commit on top of the Batch 1 checkpoint. Its own hash is
reported with the batch rather than written here, since a file cannot name
the commit that contains it. `/docs/` is git-ignored, so the report was force-added on its own —
`LOCAL_ACCESS.md`, the screenshots and every `.env` file stay untracked, as
in Batch 1. The staged diff was scanned for credentials before committing
and contains none.

Files in the checkpoint:

```
M	app/DTOs/Journeys/JourneyPriceQuote.php
M	app/Enums/AgeBand.php
M	app/Filament/Resources/JourneyBookingResource.php
M	app/Filament/Resources/JourneyBookingResource/Actions/JourneyBookingActions.php
M	app/Filament/Resources/JourneyDepartureResource.php
M	app/Filament/Resources/JourneyDepartureResource/Actions/JourneyDepartureActions.php
M	app/Filament/Resources/JourneyResource.php
M	app/Filament/Resources/JourneyResource/Schemas/JourneyPricingSection.php
M	app/Filament/Resources/JourneyResource/Schemas/JourneyTextFields.php
M	app/Filament/Resources/JourneyReviewResource.php
M	app/Http/Resources/Api/Public/Journeys/JourneyDetailResource.php
M	app/Services/Journeys/JourneyBookingPricing.php
M	app/Services/Journeys/JourneyCatalogue.php
M	app/Services/Journeys/JourneyCostPricing.php
M	app/Services/Journeys/JourneyDepartureCosting.php
M	app/Services/Journeys/JourneyDepartureReconciliation.php
A	app/Support/Journeys/JourneyLabel.php
A	app/Support/Localization/LocalizedText.php
A	docs/usability-testing/BATCH_2_REPORT.md
M	resources/lang/ar/admin.php
M	resources/lang/ar/journey_setup.php
M	resources/lang/en/admin.php
M	resources/lang/en/journey_setup.php
A	resources/views/filament/journeys/booking-quotation.blade.php
M	resources/views/filament/journeys/pricing-preview.blade.php
M	tests/Feature/JourneyOwnerPricingTest.php
A	tests/Feature/Journeys/AdminBookingConfirmationAndListTest.php
A	tests/Feature/Journeys/AdminBookingLiveQuotationTest.php
A	tests/Feature/Journeys/AdminJourneyLabelsAndLocalizationTest.php
M	tests/Feature/Journeys/JourneyAdminTest.php
A	tests/Feature/Journeys/JourneyGuideServiceConfigurationsTest.php
A	tests/Feature/Journeys/JourneyIdentityAndSlugTest.php
A	tests/Feature/Journeys/JourneyMarkupBulkApplyTest.php
```

Not pushed, not merged, not deployed. Production was not accessed. The
development database `vtravel` was not opened or migrated. No credential or
environment value appears in this report; the local access notes stay out of
version control, as in Batch 1.

Batch 3 has not been started.
