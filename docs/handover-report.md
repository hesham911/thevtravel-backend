# theVtravel handover report

**Result: PARTIAL — technical acceptance passes; owner/legal publication approval remains outstanding.** A fresh MySQL database plus the source files reproduces the **current candidate CMS baseline**. It cannot yet be called the approved website. Existing local journey/demo records are intentionally absent from fresh installation.

1. **Implemented:** fixed booking draft resets, Contact translation eligibility, public locale selection, missing structured-item translations, multilingual cache invalidation, destructive section replacement, source media seeding and public crawler forwarding. Existing uncommitted work was retained. No commit, push, deployment, production change or existing-database reset occurred.
2. **Coverage:** English, French, German, Russian, Chinese and Ukrainian across public routing/API, CMS content tabs, default pages, metadata and sitemap. Arabic selection is removed; legacy `/ar/...` public URLs redirect to English. Stored Arabic values and harmless admin/RTL infrastructure remain. Booking/review interface gaps were translated; journey records/content/images were not changed.
3. **Legal:** full editable drafts cover bookings, payments, cancellation/refunds, responsibilities/liability, data, cookies, retention, providers and rights in all six languages. They remain noindex and outside the sitemap. Proposed terms: 48-hour journey / 24-hour transfer cancellation windows and a five-business-day refund initiation target, subject to approval. Missing entity/controller/address/licence, retention, transfer/provider and other material facts remain explicit. See [legal review and research sources](legal-review-notes.md) for exact decisions and system differences.
4. **Images:** reused the existing Nile felucca visual for the incorrect local hero and seeded it from backend source assets. Optimized 13 non-journey raster sources: approximately **6.19 MB → 0.71 MB** for the largest active variants (89% reduction). Added mobile About/Home variants, lazy below-fold images, LCP preloads, compressed theme logos and a **1200×630** OG image. Backend defaults attach three source WebP photos plus SVG icons. Some original heroes are only 480–1090 pixels wide: high-density detail remains limited by supplied originals; higher-resolution originals are a visual recommendation, not an invented asset.
5. **Booking:** regression tests and an actual browser verified 3 adults plus date survive language switching, closing/reopening and route unmount/remount. Drafts are tied to journey identity/age-band compatibility, expire after 24 hours or a past travel date, clear after success and do not store payment fields. They use app-session memory, not durable storage across a full reload. No booking was submitted during acceptance.
6. **SEO/crawlers:** neutral emails/URLs/phone numbers do not require translations; genuinely missing prose still prevents indexation. Fresh Contact is eligible in all six languages. Nuxt `/sitemap.xml` and `/robots.txt` return **200**, preserve XML/text content types and delegate to Laravel. Sitemap XML has **36 URLs** on `https://thevtravel.com`, excluding legal drafts, Arabic and private paths. Robots declares the production sitemap. Sitemap invalidation/TTL remain automatic.
7. **Fresh MySQL:** used only disposable `vtravel_handover_20261114`, with isolated storage and repeated clean migrations/seeding. Result: **9 pages, 36 sections, 58 items, 9 FAQs, 8 categories, 43 media, 0 journeys, 0 testimonials**. Repeated seeds produced the same baseline. All **43 media URLs returned 200**. No development upload was needed. `cms:baseline --check` passes.
8. **Verification/decisions:** **52 focused PHP tests (1,703 assertions)**, **13 frontend tests**, localized SSR, scoped PHPStan, Pint and production Nuxt build pass. Browser coverage included 192 desktop/mobile visits comparing existing and fresh sites, then 48 final localized page checks: no overflow/hydration errors. Owner review of wording/crops, higher-resolution originals, legal facts and commercial proposals remains. No production-readiness claim is made.
9. **Review locally:** existing site: `http://127.0.0.1:3017/en`; fresh candidate: `http://127.0.0.1:3018/en`. Select each of the six languages and review at desktop/mobile widths. On an existing local journey, select 3 adults/date, close, change language and reopen. Review both legal pages and the two crawler endpoints. Existing CMS: `http://thevtravel-backend.test/admin`; isolated candidate CMS: `http://vtravel-handover-backend.test/admin`. Local previews are running for this session; their data/storage are disposable.
10. **Production configuration:** follow [the separate Hostinger Node.js instructions](hostinger-node-production.md). Use server-side Nuxt, the actual Laravel HTTPS origin, `NUXT_PUBLIC_SITE_URL=https://thevtravel.com` and `SEO_PUBLIC_BASE_URL=https://thevtravel.com`. Keep the generated Hostinger routing; do not introduce a second sitemap/robots implementation. The backend production hostname is still to be supplied.
11. **Changed files:** see [the scoped file list](handover-files.md). Pre-existing changes outside that list remain the owner’s work. `.env` received the local public SEO origin; it is not a source baseline or a production configuration change.
12. **Approval synchronization:** `database/data/approved-content.json` is authoritative for fresh CMS content, FAQ catalogue/memberships, allowlisted public settings and source-media references. `database/data/pages/*` and page seeders are the foundation before a captured baseline exists; frontend text/media remain runtime fallbacks. Normal seeding imports the baseline only into absent records and preserves existing editorial changes. After approval, use the controlled process below. Do not capture an unreviewed local database merely to silence a mismatch.

## Synchronizing reviewed edits

From the **source backend repository**, after editing and reviewing the intended CMS database:

```sh
php artisan cms:baseline --capture --no-interaction
# Review database/data/approved-content.json and its media references.
```

Capture is explicitly limited to the nine designed CMS pages, their sections/cards, the default FAQ catalogue/categories and named public contact/chrome settings. It excludes journeys, customers/bookings, private settings, analytics/payment credentials and unrelated records. An upload with no matching source page/icon asset stops capture: first review that image and place its approved file in `database/seeders/assets/pages`. Files are not copied automatically from arbitrary uploads.

To capture edits made in the isolated candidate instead of the existing local database, run from the source repository with these explicit overrides:

```sh
DB_DATABASE=vtravel_handover_20261114 DB_URL='' \
LARAVEL_STORAGE_PATH=/tmp/vtravel-handover-storage-acceptance \
php artisan cms:baseline --capture --no-interaction
```

Review the source diff, run the focused handover tests, then seed **a separate disposable database** and run `php artisan cms:baseline --check --no-interaction` against that database. Verify images and the six-language pages again. Normal fresh installation is `php artisan migrate --seed --no-interaction` with the intended empty database correctly configured. Never run `migrate:fresh` against the existing local or production database.

The baseline reproduces edited titles, section ordering, deliberate card removals and source assets. New page/FAQ kinds outside the allowlist need an explicit source-definition change before capture. The baseline filename does not constitute owner approval of legal or commercial terms.
