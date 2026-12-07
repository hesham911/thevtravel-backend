# Admin Usability Batch 3 — Unified Departure Workspace

Branch `admin-usability-batch-3`, cut from the Batch 2 checkpoint `1b6dd7b`.
Nothing is committed: this batch is for owner review first.

Everything below was exercised on the isolated usability database
`vtravel_usability_20261207`. The development database `vtravel` was never
opened, migrated or written to; every fixture script begins by reading
`SELECT DATABASE()` and throwing if the answer is anything else. The three
commercial journeys (ids 1, 2, 3) were not touched. Every record created for
this batch is prefixed `TEST ONLY`. No credentials or local configuration
values appear in this report or in its screenshots.

---

## 1. Branch, baseline and preservation

`admin-usability-batch-3` was cut from `1b6dd7b`. The Batch 1 and Batch 2
implementations and their business decisions were preserved: the readiness
gate, the future-completion guard, the conditional guide configuration, the
one-owner-per-amount rule, the journey identity section, the markup
apply-to-all, the live quotation, and the bilingual reconciliation labels all
remain in place and are still covered by their own tests.

Nothing in Core was redesigned. No new financial concept, no new column, no
new migration: the batch adds two action classes, one read-model service, one
schema class, three test files and translation keys.

Change inventory:

| File | Status | Size |
| --- | --- | --- |
| `app/Actions/Journeys/AssignBookingsToDeparture.php` | new | 122 lines |
| `app/Actions/Journeys/SaveDepartureOperationalCosts.php` | new | 316 lines |
| `app/Services/Journeys/JourneyDepartureWorkspace.php` | new | 380 lines |
| `app/Filament/.../Schemas/DepartureWorkspaceSchema.php` | new | 584 lines |
| `app/Filament/.../Actions/JourneyDepartureActions.php` | modified | +1020/−… |
| `app/Filament/Resources/JourneyDepartureResource.php` | modified | 393 lines changed |
| `app/Filament/.../Pages/ViewJourneyDeparture.php` | modified | header reduced |
| `app/Filament/.../RelationManagers/BookingsRelationManager.php` | modified | |
| `app/Services/Journeys/JourneyDepartureCosting.php` | modified | realised cost fix |
| `resources/lang/{en,ar}/admin.php` | modified | new keys, both languages |
| `tests/Feature/Journeys/DepartureWorkspaceTest.php` | new | 9 tests |
| `app/Enums/Journeys/DriverVehicleFit.php` | new | advisory, four states |
| `tests/Feature/Journeys/DriverVehicleCompatibilityTest.php` | new | 10 tests |
| `tests/Feature/Journeys/DepartureUnifiedCostSheetTest.php` | new | 34 tests |
| `tests/Feature/Journeys/DepartureMultiBookingAssignmentTest.php` | new | 19 tests |

---

## 2. Objective: one coherent workspace

The departure page is now a single operational workspace. The header carried
eleven buttons; it carries three — put the bookings on it, record what it
cost, declare that it ran — with the six occasional moves behind one
"More actions" menu. The page is not an overcrowded header, and it is not a
list of everything the software can do.

The explicit rejection in the brief — *having to open a separate modal for
every operational expense* — is answered in §6 and verified in §15.

---

## 3. Approved structure (A–F)

The page is assembled by `DepartureWorkspaceSchema` in the approved order:

| | Section | What it answers |
| --- | --- | --- |
| A | **Departure** (`section_departure`) | Journey, date, status, vehicle, head count |
| — | **Readiness** (`readiness_heading`) | The gaps that stop it being ready |
| B | **Bookings** (relation manager) | The parties on board |
| C | **Crew** (`section_crew`) | Driver and guide, as assigned |
| D | **Reconciliation** (`reconciliation_heading`) | Every expense, estimated beside actual |
| E | **Economics** (`section_economics`) | Revenue, estimated cost, realised cost, margin |
| F | **Obligations** (`operational_obligations`) | What is still owed to providers |

**A record is named the way an operator knows it.** The journey appears by
its title; the slug is nowhere on the page as a label. Expenses appear by the
journey's own label for them, never by the `item_key` they are associated
with. Both are regression-tested:

```php
->assertSee('Attraction permits')
->assertDontSee('item_permits');
```

**Settlements are kept apart from cost recording.** Agreeing a fee with a
driver and *paying* that driver are two different acts with two different
permissions and two different places on the page: the fee is part of the cost
sheet, the payment is an obligation in section F.

---

## 4. Multi-booking assignment in one operation

`AssignBookingsToDeparture` puts a set of bookings on a departure as one
administrative act. The administrator ticks the bookings in one checkbox
list — each row showing its reference, party size and price — and submits
once.

It introduces no assignment rules. Every rule (journey, date, commercial
state, exclusivity, duplicate assignment, capacity, row locks) stays in
`AssignBookingToDeparture`, which it calls once per booking. It contributes
exactly two things: one transaction around the set, and a deterministic order
(by id, so two administrators submitting overlapping sets take the same locks
in the same order and the second waits rather than deadlocks).

**No misleading partial result.** The whole set is one transaction; each
inner call is a savepoint. The first refusal rolls the entire set back and the
message names the booking that caused it. A half-merged departure is never
left behind.

**No silent private-to-shared authorization.** A private booking that would
be made to share still requires the recorded authorization note; the action
passes `$sharing` through to the inner action, which refuses without it. The
workspace surfaces this with `sharingNeedsAuthorization()` so the field
appears before the submit, not after the refusal.

Capacity needs no arithmetic here: the inner action counts the party from the
locked rows each time, so the fourth booking of a set is checked against the
three already added inside the same transaction. The combined set is validated
by construction rather than by a second calculation that could disagree.

**Confirmation names what it did** — `:count bookings, :travellers
traveller(s), assigned to this departure: :references` — rather than
reporting an unqualified success.

---

## 5. Vehicle rules and the driver conflict warning

The vehicle rules are unchanged and still enforced by the same code: private
car 1–3, microbus 4–8, minibus 9–16; children count toward the party; 12, 16
and 255 remain distinct limits with distinct meanings.

One defect was found here and fixed (see §15, defect 1): the projection shown
before assignment called `VehicleCategory::forGroupSize()`, which never
returns `PrivateCar`, so a party of two travelling alone on a private booking
was projected into a microbus. `neededVehicle()` now reproduces
`JourneyDeparture::requiredVehicle()`'s exclusivity test for the prospective
set:

```php
$exclusivePrivate = $onBoard->count() + $selected->count() === 1
    && ($onBoard->first() ?? $selected->first())?->booking_type === JourneyBookingType::Private;
```

### A driver's own vehicle is not matched against the departure's class

`b3-04-cost-sheet-filled-crew.jpg` shows a driver who runs a **Microbus**
assigned to a departure whose vehicle reads **Private car**, with a
transportation fee of 6 200 EGP against a 6 000 EGP budget. The system
permitted it. That is existing, deliberate behaviour, unchanged by this
batch; the unified form merely put the two facts side by side on one screen
for the first time. Recorded here so the owner can see it described rather
than discover it.

**The two facts answer different questions.**

- `JourneyDeparture::requiredVehicle()` is a **pricing and capacity** fact: the
  class the party needs, which decides the price band the customer was quoted
  and how many people may board. On this departure it is derived, not
  recorded — `vehicle_category` is `null`, so "Private car" is computed from
  the party (one exclusive private booking, two travellers, which a private
  car seats) every time the page is read.
- `Driver->car_type` / `passenger_capacity` is a **provider** fact: which van
  that driver actually runs. Here, a Toyota Hiace seating 8.

**Why assigning the microbus is allowed.** `AssignJourneyDriver` validates
four things — the departure still accepts assignment changes, the driver is
assignable, the earning is not already frozen by completion, and the fee is a
real non-negative amount. It does not compare the driver's vehicle with the
departure's class, and `assignableDrivers()` filters only on `is_active`. Four
reasons that is right:

1. **It is not a capacity breach.** The driver's vehicle seats 8; the party is
   2. Sending a larger vehicle than the party needs is the safe direction.
   Capacity is enforced on the booking side regardless: a merge is refused
   outright above the minibus ceiling, and a merge that outgrows a *recorded*
   vehicle flags the departure for review rather than silently resizing it.
2. **No price moves.** The customer's price is read from each booking's own
   snapshot, taken at the quote. Which van turns up on the morning cannot
   re-price anybody; §4's merge rules say the same thing.
3. **The cost is recorded, not derived.** The fee is typed by hand — 6 200
   here, above the 6 000 budget — so a larger vehicle's real cost is recorded
   honestly instead of being inferred from the vehicle class.
4. **Refusing it would block legitimate dispatch.** Substituting a bigger
   vehicle when the small one is unavailable is ordinary operations. A rule
   that refused it would stop a departure that can physically run, which is
   precisely what the readiness section is written not to do.

**No restriction is introduced, and none is proposed here.** If the office
wants the record to say a microbus went out, `Change vehicle` under *More
actions* records that deliberately, which also raises the capacity cap the
booking side enforces.

A note on the fixture: the usability database contains **only two drivers and
both run microbuses**, so no private-car driver was available to choose. The
pairing in `b3-04` is partly an artefact of the synthetic data rather than a
choice made against a realistic roster.

### The advisory compatibility indicator (final correction)

The behaviour above was correct but **silent**, so the office could not tell a
deliberate substitution from a mistake. An advisory indicator now sits beside
the driver selector in the existing cost form, directly under the same-day
conflict note it is modelled on. It distinguishes four situations:

| State | When | How it reads |
| --- | --- | --- |
| `matches` | the driver's vehicle is the category the party needs | a plain statement |
| `larger_vehicle` | a different, roomier category with room for the party | a plain statement — explicitly *"a roomier vehicle is a normal substitution — nothing is refused and no price changes"* |
| `insufficient_capacity` | the party does not fit | **a warning**, prefixed ⚠, ending *"the assignment is still allowed"* |
| `unknown` | no usable capacity is recorded | a plain statement that it cannot be checked |

**A larger vehicle is never presented as an error.** Only one of the four is
a warning, and `DriverVehicleFit::isWarning()` returns true for that one
alone — pinned by a test that asserts `LargerVehicle` is *not* a warning.

**It is derived from capacity, not from the typed vehicle name.**
`drivers.car_type` is free text an administrator types ("Microbus",
"microbus", "H1", "هايس"); matching a category on that string would be a
guess dressed as a check. `passenger_capacity` is a validated integer, so the
driver's category is read from it through the same
`config('journeys.vehicles')` bands the rest of the domain already uses. A
test asserts two drivers seating eight read identically whether their
`car_type` says "Microbus" or "هايس".

**A capacity of zero is `unknown`, not `insufficient`** — that is a record
nobody filled in, not a van that seats nobody, and reporting a data gap as an
operational problem would be its own small lie.

**Nothing was restricted.** `AssignJourneyDriver` is untouched: it still
validates the four things listed above and still never compares the driver's
vehicle with the departure's class. `assignableDrivers()` still filters only
on `is_active` — no driver was removed from the selector. No pricing changed,
no database field was added, and no scheduling policy was introduced. The
regression test
`test_an_undersized_vehicle_does_not_block_the_assignment` exists precisely to
fail if any of that drifts: it assigns a driver whose van seats 3 to a party
of 8 and asserts the assignment and its fee are stored. The indicator shows
nothing when no driver is chosen or no party is on board.

New file: `app/Enums/Journeys/DriverVehicleFit.php`. New method:
`JourneyDepartureWorkspace::driverVehicleFit()`. New strings: four keys in
both `resources/lang/en/admin.php` and `resources/lang/ar/admin.php`. New
coverage: `tests/Feature/Journeys/DriverVehicleCompatibilityTest.php`, 10
tests, including one that asserts all four have a distinct Arabic string.

**Conflicting driver assignments are warned about, not authorized.** A driver
already out on another departure that day is listed with `— ⚠ n`, and a
warning placeholder appears under the selector the moment they are chosen —
before the save, not after it. The warning does not change any rule: the
assignment is still permitted, exactly as it was, and no new business rule was
introduced behind the warning.

---

## 6. Unified expense entry — the primary requirement

**The administrator records every operational expense for a departure from
one form, with one submit. There is no modal per expense.**

The "Record crew, fees and costs" form contains, in one scroll:

1. **Transportation — the vehicle and the driver.** One driver selector and
   **one** agreed amount in EGP covering the vehicle and the day's driving
   together, with the budgeted figure shown beside it. There is deliberately
   no second actual-vehicle field and no separate driver wage: a second place
   to record the van is a second place the same money gets subtracted twice.
2. **The guide**, conditionally. The row appears only when the journey
   carries a guide service item *and* the departure's configuration calls for
   one. On a journey with no `guide_service_item_key`, the section is absent
   from the form entirely and the journey's "Licensed tour guide" cost appears
   as an ordinary expense row instead (screenshot
   `b3-17-guide-absent-cost-sheet.jpg`).
3. **Everything else this departure cost** — one table, one row per budgeted
   line, each with its description, its estimate, a "what is known" selector
   and an amount box.
4. **Costs the budget did not foresee** — an "Add an unplanned cost" repeater
   in the same form, so an unbudgeted expense is entered beside the budgeted
   ones and not in a separate place.
5. One recorded FX rate and one notes field for the whole recording.

**Five states, and unknown is never zero.** Each line is answered with one of:
*missing* (not answered yet), *pending*, *incurred* (a figure), *confirmed
zero* (a confirmed nothing), *not incurred*. A row left unanswered writes no
record at all: the line stays `missing` and the departure's realised cost
stays `null` — incomplete, which is the honest answer. An empty box is never
read as a zero. Typing an amount beside "not established yet" is refused
rather than reconciled.

**The confirmation counts what it saved and what it did not**: `Saved: :expenses
expense(s) and :agreements agreement(s). Left unanswered: :unanswered.` Saving
a form whose agreements are unchanged reports `0 agreement(s)` — it does not
claim work it did not do.

**Row identity is positional.** Filament re-keys repeater items between
renders, so the browser's keys are not trusted: the rows are matched to the
journey's cost lines by position, and a submission whose row count does not
match the departure's current cost sheet is refused outright with
`error_cost_sheet_changed` ("… Nothing was saved — reopen the form and enter
the figures again."). A crafted `key`/`label` in the payload is ignored; this
is regression-tested.

---

## 7. One authoritative owner per amount

`SaveDepartureOperationalCosts` writes nothing itself. Every amount keeps the
one record it already had, written by the action that already owned it:

| Amount | Owner | Column |
| --- | --- | --- |
| Combined transportation fee | `AssignJourneyDriver` | `journey_departures.agreed_transportation_fee_egp` |
| Guide fee, where one applies | `AssignTourGuide` | `journey_departures.agreed_guide_fee_egp` |
| Every other expense | `RecordDepartureExpense` | one `journey_departure_expenses` row |

**Permissions are per operation, not per form.** `record_expenses`,
`assign_driver` and `assign_tour_guide` stay three separate authorities. Each
is checked here before its block is read, and checked again inside the action
that performs it. A payload carrying a block its author may not perform is
refused outright rather than partly applied — the fields are not rendered for
them, so such a payload did not come from the form.

**No repeated financial side effects.** Re-submitting the form with unchanged
agreements performs no write and reports `0 agreement(s)`. The whole
submission is one transaction: a refusal anywhere rolls back everything, so a
half-saved cost sheet never reads as a complete one.

**Refusals are reported accurately.** The confirmation distinguishes what was
saved from what was left unanswered, and a refusal names its cause rather
than reporting a generic failure.

---

## 8. Reconciliation and profitability semantics

Unchanged, and still the batch's hardest constraint to honour.

`JourneyDepartureEconomics::actualCostEgp()` is obligations **plus** expenses,
and is `null` while any line is unresolved. The two currencies never meet: USD
revenue and EGP costs are reconciled only through the departure's one
immutable reporting rate, recorded once per aggregate recording and fixed on
later edits.

One defect was found and fixed here (see §15, defect 3): the page's "Actual
cost (EGP)" entry read `JourneyDeparture::actualExpensesEgp()`, which sums
only the expense rows and cannot see the two agreed fees. The same operation
therefore showed two different costs on one screen, and the smaller one was
labelled "Actual cost". It now reads the costing service, like the dollar
figure beside it:

```php
->state(fn (JourneyDeparture $record): string => self::workspace()->economics($record)->actualCostEgp() === null
    ? '—'
    : Egp::formatWithCurrency(self::workspace()->economics($record)->actualCostEgp())),
```

Regression test: a departure crewed at 8 500 + 1 200 with 5 200 and 950 of
expenses must show 15 850.00 EGP and must **not** show 6 150.00 EGP.

---

## 9. Readiness

Readiness is unchanged in meaning and is now a section of the workspace rather
than a badge the page asked four separate questions to build. It lists the
gaps that stop a departure being ready, and the list is conditional in the
same way the configuration is: a journey with no guide shows three items, a
journey whose departure includes a guide shows the guide gap until one is
assigned and a fee agreed.

---

## 10. Completion

Completion still goes through `CompleteJourneyDeparture`. The future-date
guard is untouched and no completion date was faked anywhere in this batch;
the one completed fixture used in tests is created through the factory's
`completed()` state with a past date.

Once a departure is completed, the operational actions disappear and the
financial ones stay: a driver or guide is commonly paid days later.
Regression-tested, and verified in the browser
(`b3-10-completed-actions-narrow-to-financial.jpg`,
`b3-11-settled-after-completion.jpg`).

---

## 11. Provider agreements

Unchanged. Agreeing a fee and settling it remain two acts: the agreement is
part of the cost sheet and is owned by the assignment actions; the settlement
is an obligation in section F, performed by the payment actions under
`pay_driver` / `pay_guide`. Nothing in this batch moves money.

---

## 12. Presentation, language and layout

Verified at 1440×900 (a laptop width) throughout. The workspace is one column
of sections; the cost sheet's expense table fits without horizontal scrolling
and the unplanned-cost repeater sits inside the same form.

- **No duplicate financial input controls.** One transportation amount, one
  guide amount, one amount box per expense line, one FX field for the
  recording. There is no second place to enter any of them.
- **No raw keys or slugs** anywhere on the page or in the form.
- **English and Arabic (RTL) both verified** in the browser:
  `b3-13-workspace-arabic-rtl.jpg`, `b3-14-reconciliation-arabic-rtl.jpg`,
  `b3-15-cost-sheet-arabic-rtl.jpg`. Layout mirrors correctly, all new strings
  are translated in both files.

One honest note: on the *synthetic* journeys created for this batch, expense
descriptions render in English under Arabic. That is the fixture, not the
page — those journeys' own `label` JSON carries only an `en` entry, because
they were created quickly through the admin UI. The commercial journeys carry
both locales and render correctly, as Batch 2 verified.

---

## 13. Authorization

Reviewed per section and per action. The risk the brief names — *a
multi-record workspace accidentally granting all actions through a single
broad permission* — is tested directly.

- A **dispatcher** (`view`, `update`, `assign`, `bookings.view`) sees the
  departure, the bookings and the readiness, and sees **no money at all**: the
  economics, obligations and reconciliation sections are absent rather than
  empty, the figures are nowhere in the rendered output, and the bookings
  table hides its collected/outstanding columns.
- An administrator with **`view_financials` and nothing else** sees every
  figure and gets **none** of the four actions:
  `assignBookingsToDeparture`, `recordDepartureCosts`, `payTransportationFee`,
  `payTourGuide` are all hidden.
- Inside the one cost form, the three abilities stay separate (§7).

Verified in the browser with a restricted administrator
(`b3-16-restricted-admin-no-actions-no-money.jpg`).

---

## 14. Performance

The page asked the same three services a dozen times per render — the
economics section reads the costing service in eight entries, the readiness
badge asked four times, and the costing service assembles the whole
reconciliation internally. No extra queries (the relations are eager-loaded),
but a dozen passes over the journey's configuration with bcmath and
localisation on every line.

`JourneyDepartureWorkspace` asks each service once per render. **It is not a
cache and no caching infrastructure was introduced.** The memo lives for one
request and is keyed by a fingerprint of everything the answers depend on —
the departure's operational and financial columns, its expense rows, the
bookings on board — so any write moves the fingerprint and the next render
computes again. A stale financial figure after a save would be worse than a
slow one.

There is no per-booking or per-expense query multiplication, and that is
asserted rather than asserted-by-hand: `DepartureWorkspaceTest` renders a
departure with one party, then one with eight parties and two answered expense
rows, and requires the second to cost no more than the first plus six queries.

---

## 15. Browser verification

Driven through the admin panel at `admin.thevtravel-backend.test` against the
isolated usability database, with synthetic `TEST ONLY` records only.

### Scenarios

| | Scenario | Evidence |
| --- | --- | --- |
| **A** | A private party assigned as its own operation; the projection names the private car | `b3-01-assign-selector-private.jpg` (see the caveat below) |
| **B** | Two group parties merged into one van in **one** operation | `b3-08-merge-two-bookings-one-operation.jpg` |
| **C** | Three guide configurations: mandatory, optional-chosen, optional-not-chosen, and a journey with no guide item at all | `b3-17-guide-absent-cost-sheet.jpg`, plus the three departures' pages |
| **D** | The whole cost sheet entered in one form and one submit | `b3-02`…`b3-05`, `b3-06-reconciliation-after-one-save.jpg` |
| **E** | Unknown is not zero; economics stay incomplete | `b3-09-unknown-is-not-zero.jpg`, `b3-07-economics-and-settlements.jpg` |
| **F** | A completed departure: operational actions gone, settlements still available | `b3-10`, `b3-11` |
| **G** | A guide **and** a transportation fee actually paid, after completion | `b3-11-settled-after-completion.jpg` |

Scenario C in detail. Journeys 7 (`synthetic-guide-optional`) and 8
(`synthetic-guide-absent`) were published through the admin UI and given one
departure and one booking each:

- **Departure 7**, optional guide *not* chosen: "No guide on this journey", no
  guide line, readiness lists three items.
- **Departure 8**, optional guide *chosen*: "This departure includes a guide
  and none is assigned", "No fee has been agreed with the guide", and a
  "Private tour guide" reconciliation line.
- **Departure 9**, journey with no `guide_service_item_key`: the cost sheet has
  no guide section at all, and the journey's "Licensed tour guide" cost line
  appears as an ordinary expense row among "Attraction permits" and "Lunch".

**One submit, verified at the database.** On a departure with two budgeted
expenses, one submission wrote the driver, the guide, both agreed fees, both
budgeted expenses, one unplanned expense and the FX rate. Confirmed by reading
the rows back, not by trusting the notification. Re-saving with unchanged
agreements reported `0 agreement(s)`.

### Provider payments — completed in the browser, verified at the database

**Browser verification of guide payment is COMPLETE.** Both provider
settlements were carried out through the admin panel on departure 6
(`DEP-BR94RY9B`), and the stored rows were read back rather than the
notification being trusted.

#### Correcting an earlier chronological error in this report

An earlier draft read the guide payment's stored `tour_guide_paid_at`
(20:08:00) as the moment the payment was recorded, and set it against the
completion at 20:08:27 while still claiming the payment came after
completion. Those two statements contradicted each other. **The claim was
right and the evidence cited for it was the wrong column.**

Two different timestamps are involved, and the batch had been conflating
them:

- **The effective payment date** — `tour_guide_paid_at` /
  `transportation_fee_paid_at`. This is *entered by the administrator* in the
  payment form (`RecordTourGuidePayment` reads `$data['paid_at']` and falls
  back to now only when it is left blank). It records when the money changed
  hands, which may be a date in the past, and it carries minute precision
  because that is how it is typed.
- **The execution timestamp** — the `created_at` of the activity-log entry
  the action writes. This is the moment the administrator pressed the button
  and cannot be edited.

Read on the execution timestamps, the sequence is unambiguous:

| Activity row | Event | Executed at |
| --- | --- | --- |
| 76 | `journey_departure.completed` | 2026-12-07 **20:08:27** |
| 77 | `journey_guide_payment.recorded` | 2026-12-07 **20:08:54** |
| 78 | `journey_transportation_payment.recorded` | 2026-12-07 **20:09:26** |

The guide payment was executed **27 seconds after** the departure completed,
and the transportation payment 59 seconds after that. The existing evidence
does establish post-completion guide payment, so no additional browser
verification was required and none was performed.

The effective dates the administrator typed sit beside them in the same
activity rows, and this is where the apparent contradiction came from: the
guide payment carries `"paid_at": "2026-12-07 20:08:00"` — a minute-precision
effective date that rounds *below* the completion second — while the
transportation payment carries `"paid_at": "2026-12-07 20:09:00"`. **An
effective date earlier than the completion instant is not a defect and no
policy was changed to accommodate it:** a provider genuinely paid in cash
before the office recorded the departure as complete should record the date
the cash moved, not the date the clerk typed it.

The settlements themselves:

| | Guide | Transportation |
| --- | --- | --- |
| Agreed fee | `agreed_guide_fee_egp` 3 000.00 | `agreed_transportation_fee_egp` 9 000.00 |
| Paid | `tour_guide_paid_egp` **3 000.00** | `transportation_fee_paid_egp` **9 000.00** |
| Effective date (entered) | 2026-12-07 20:08:00 | 2026-12-07 20:09:00 |
| Executed (activity log) | 2026-12-07 **20:08:54** | 2026-12-07 **20:09:26** |
| Recorded by | admin 2, `usability@thevtravel.test` | admin 2 |
| Reference | `TEST ONLY CASH-001` | `TEST ONLY CASH-002` |

Both were therefore recorded after completion — the behaviour §10 claims, and
the reason the financial actions outlive the operational ones.
`b3-11-settled-after-completion.jpg` shows the resulting state: *Guide
payment — Paid in full*, *Transportation fee paid 9 000.00 EGP*,
*Transportation still owed 0.00 EGP*, and the financial position *Complete:
every applicable expense is answered*.

A transportation fee was also settled on departure 1 (8 500.00 EGP, by the
same admin) earlier in the batch.

### Caveat on `b3-01-assign-selector-private.jpg`

**This frame predates the fix for defect 2 below.** It was captured before
`profitSentence()` learned about the empty departure, so its projection still
reads *"Estimated profit after this assignment is $46.00. The profit as the
departure stands cannot be estimated: the journey is missing operating costs
for this party size, or no exchange rate is configured."* — the misleading
clause that defect 2 removes.

What `b3-01` is still valid evidence for is the **vehicle** projection: *"They
travel in the same Private car, which seats 3"*, which is defect 1's fix
working. The corrected profit wording is shown in
`b3-08-merge-two-bookings-one-operation.jpg`: *"Estimated profit once this
assignment is made: $405.00."*, with no "cannot be estimated" clause. The
screenshot was deliberately not re-taken; the fix is pinned by a regression
test (`test_the_first_assignment_is_not_explained_as_a_missing_cost`) rather
than by a picture.

### Defects found in the browser and fixed

| | Defect | Fix |
| --- | --- | --- |
| 1 | The pre-assignment projection put a lone private party in a microbus (`forGroupSize()` never returns `PrivateCar`) | `neededVehicle()` reproduces the exclusivity test; regression test |
| 2 | The *first* assignment onto an empty departure was explained as "cannot be estimated", because the before-figure does not exist | `profitSentence()` takes `$departureIsEmpty` and uses `profit_projection_first`; regression test |
| 3 | "Actual cost (EGP)" showed only the expense rows, understating the realised cost beside its own dollar figure | reads `JourneyDepartureCosting`; regression test (§8) |
| 4 | The same-day driver warning only appeared **after** the save | the placeholder's content and visibility are `fn (Get $get)` closures over the live selector value; regression test |

Each of the four is a real defect the unified workspace exposed, and each now
has a test that fails without the fix.

---

## 16. Automated regression and suites

Run sequentially — never in parallel against the same database.

### New regression coverage

| File | Tests | What it pins |
| --- | --- | --- |
| `DepartureMultiBookingAssignmentTest` | 19 | the set is applied whole or not at all; the projection names the right vehicle, including the private car for a lone private party; the first assignment is not explained as a missing cost; the confirmation names every booking it assigned; private-to-shared still needs its authorization |
| `DepartureUnifiedCostSheetTest` | 34 | one submit writes crew, both agreed fees, budgeted and unplanned expenses and the FX rate; unknown is never zero; an amount beside "not established yet" is refused; positional row matching and the changed-sheet refusal; the confirmation counts saved and unanswered; the same-day driver warning appears before the save; per-operation permissions inside one form |
| `DepartureWorkspaceTest` | 9 | titles not slugs, labels not keys; each section answers to its own permission; `view_financials` grants no action; the realised cost includes the agreed fees; settlements outlive completion; rendering is query-bounded |
| `DriverVehicleCompatibilityTest` | 10 | the four compatibility states; a larger vehicle is not a warning; a missing capacity is `unknown`, not `insufficient`; free-text `car_type` decides nothing; an undersized vehicle still does not block the assignment; both languages |
| **Total** | **72** | |

### Suites, run sequentially

| Run | Result |
| --- | --- |
| The four Batch 3 files | **72 passed**, 244 assertions |
| `tests/Feature/Journeys` | **563 passed**, 3 385 assertions (before the final correction) |
| Full backend suite, **after the final code change** | **2 239 passed, 8 failed**, 13 864 assertions |
| Concurrency suite (`DB_DATABASE=vtravel_financial_fixes_20261125`) | **7 passed**, 35 assertions |
| `vendor/bin/pint --dirty --format agent` | `{"result":"passed"}` |

Each run was executed on its own, one after another. No two mutation-based
test processes were run against the same database at the same time.

**The eight full-suite failures are the stated baseline's eight, unchanged.**
Seven are `FinancialIntegrityConcurrencyTest`, which refuses by design to run
against anything but its dedicated disposable database — those seven pass when
given it, as the row above shows. The eighth is
`Tests\Feature\Cms\Phase4FinalQaTest > fresh seed creates exactly the defined
pages and sections`, which pins a hardcoded list of nine CMS page keys that the
seeder now exceeds by one (`transfers`). It is pre-existing and unrelated: this
batch touches no CMS code, seeder or content registry. It was left alone rather
than edited, because changing an unrelated test to make a suite look green is
exactly the thing the brief guards against.

The passing count moved 2 167 → 2 239: **+72**, exactly the tests this batch
adds (62, plus the 10 covering the final compatibility correction). No
previously passing test was broken, and the final correction introduced no
new regression.

The concurrency suite was re-run after the final code change and still passes
on its dedicated database, so the financial and operational safeguards it
guards — closure versus backdated posting, double reassignment, the two
overfill races, the FX snapshot race and double completion — are preserved.

One pre-existing flake was fixed, in a test this batch's work made fail
intermittently: `JourneyGuideServiceConfigurationsTest`'s merged-departure
fixture drew random party sizes that could exceed the microbus on a journey
with no minibus cost configured. The fixture is now pinned to two adults with a
comment explaining why. The assertion itself was not weakened.

Formatting note: Pint's first pass fixed three whitespace fixers in
`JourneyDepartureActions.php`; the three test files were re-run afterwards and
still pass.

---

## 17. Scope

Nothing outside the brief was touched.

- The isolated usability database `vtravel_usability_20261207` was used for all
  browser work; every fixture script refuses to run against any other database.
- `vtravel` was not opened. Production was not accessed.
- The three commercial journeys were not modified. All synthetic records are
  prefixed `TEST ONLY`.
- Mutation-based tests were run sequentially; the concurrency suite was run
  against its own disposable database.
- No completion date was faked and the future-date guard was not weakened.
- Nothing was committed, pushed, merged or deployed.
- No credentials or local configuration values appear in this report.

### Explicitly still outstanding

Three verification requirements remain **open**. None was addressed by this
batch and none should be read as closed by anything above.

1. **Real concurrent customer collection.** The existing seven concurrency
   cases do *not* verify it — they cover closure versus backdated posting,
   double reassignment, two overfill races, the FX snapshot race and double
   completion. No dedicated concurrent collection test was added or executed.
   The requirement stands exactly as it did before Batch 3.
2. **Public frontend verification.** Everything in this batch was exercised
   through the admin panel. The public-facing site was not opened, and no
   customer-side flow was verified against these changes.
3. **Final end-to-end operational verification.** The scenarios in §15 each
   exercise a part of the operation. A single uninterrupted run of a real
   departure from booking through assignment, costing, completion and
   settlement — on realistic rather than synthetic data — has not been
   performed.

**Closed by this batch:** browser verification of provider payment. A guide
payment and a transportation payment were both completed in the admin panel
and confirmed against the stored rows (§15). That item needs no further work.

---

## 18. Answer to the brief's explicit question

> *Explicitly report whether the administrator can enter multiple operational
> expenses without opening an independent modal for each one.*

**Yes.** One form, opened once, holds every operational expense a departure
incurs: the combined transportation fee, the guide fee where one applies,
every budgeted cost line in one table, and any number of unplanned costs added
in the same form — saved by one submit, in one transaction, writing through
the actions that already owned each amount.

This is not the weaker claim the brief warns against. The actions are not
merely *co-located on one page*: the expense entry itself is one form with one
submit. The browser verification in §15 confirms it by reading the written rows
back from the database after a single submission — driver, guide, two agreed
fees, two budgeted expenses, one unplanned expense and the FX rate, from one
"Save the day's costs".

Batch 3 is complete. Batch 4 has not been started and awaits owner approval.
