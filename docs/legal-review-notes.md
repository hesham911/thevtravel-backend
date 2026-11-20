# Legal drafts and approval record

Review date: 14 November 2026. Status: **unapproved drafts, noindex, excluded from sitemap**. English, French, German, Russian, Simplified Chinese and Ukrainian carry equivalent sections. No Arabic website translation was created.

## Verified application behavior

- Journey/transfer forms create requests, followed by manual availability/price confirmation. They collect contact/trip details and do not collect cards or initiate online payments. Cashier being installed does not establish a public checkout.
- Journey requests collect adult counts and children’s ages/birth dates. Transfers also accept addresses, optional coordinates, times, passengers and luggage. Contact messages are stored in Laravel.
- Cancellation is an administrator action. The journey model records a 48-hour notice assessment relative to **00:00 on the travel date in the application’s UTC timezone**. It does not automatically charge a late fee or refund money.
- Transfer refunds are records of money returned manually; recording a refund does not send it. No automatic general deletion schedule was found for requests/messages.
- Reviews use personal token links; public photographs require publication consent and approval. Public review data omits contact details.
- Language/theme cookies last up to one year. Their localStorage mirrors have no automatic expiry; catalogue browsing uses tab-session storage. Journey drafts use app memory, expire on restoration after 24 hours/past travel date, and clear on full reload or successful submission.
- Map defaults: OpenFreeMap tiles and the Laravel proxy to OpenStreetMap Nominatim. WhatsApp is an external channel. GA/pixel settings exist in Laravel but are not loaded by the reviewed Nuxt frontend. Sentry is installed; production activation/payloads remain unverified. Hostinger is the selected host; its data-centre location is unknown.

## Proposed commercial terms — approval required

Unconfirmed requests: withdraw without a cancellation fee. Standard confirmed journeys: free cancellation at least **48 hours** before the agreed start. Standard transfers: **24 hours** before pickup. Use **Europe/Cairo** local time. Later cancellations/no-shows: only reasonable, documented, unrecoverable costs disclosed and agreed in advance, capped at the service price; return the paid balance. Disclose special ticket/supplier restrictions before confirmation and preserve mandatory rights.

If the operator cannot supply the service, offer an alternative only by agreement or refund the unprovided service without a cancellation penalty. Proposed refund target: initiate within **five business days**, preferably by the original agreed method; provider settlement can take longer. No undisclosed administration deduction. These are recommendations, not existing operational guarantees.

**Implementation differences:** the proposed start-time/Cairo cutoff differs from the model’s date-only/UTC calculation. Transfers have no verified automatic 24-hour policy, refunds are manual, and the proposed refund target has no workflow enforcement. No pricing, payment, cancellation or refund business logic was changed. Approval alone will not implement these proposals.

## Missing facts that wording cannot replace

Before publication, identify the actual contracting entity and data controller, legal/business address, applicable commercial/tax/tourism registrations and licences, privacy officer/contact and any required representative. Confirm service-provider role and insurance, legal grounds and child/sensitive-data permissions, Egyptian data-processing/transfer licensing obligations, processing/backup countries and safeguards, provider contracts, retention/deletion criteria and implementation, complaint handling and any optional tracking consent. Verify configured email inboxes are staffed. Decide cancellation/refund terms, waiting/flight-delay terms, governing law/disputes, and effective dates. Do not infer a licence, address, legal entity or data location from the website brand or hosting choice.

## Research and its limits

- [Egypt’s tourism ministry — company licensing](https://trans.hajj.gov.eg/Informations/InformationsLicenses.aspx) and [official investment guidance](https://www.investinegypt.gov.eg/PublishingImages/Lists/ContentPageDetails/AllItems/Tourism%20Activities.pdf): establish that tourism licensing needs examination; no theVtravel licence was verified.
- [WIPO: Consumer Protection Law 181/2018](https://www.wipo.int/wipolex/en/legislation/details/19866), [UNEP’s legislative summary](https://leap.unep.org/en/countries/eg/national-legislation/consumer-protection-law-no181-2018), and [Egypt’s Ministry of Finance: 2024 amendment](https://mof.gov.eg/ar/legislation/legislation-6643253a8897b900092f6319): support review of supplier identity, price/tax information and mandatory consumer protections. The draft does not assume every tourism service has an unconditional cooling-off right.
- [Egypt’s Personal Data Protection Center](https://pdpc.gov.eg/) and its [indexed DPO guidance](https://pdpc.gov.eg/assets/pdf-data/Guidelines/DPO.pdf) identify Law 151/2020 and Regulations 816/2025. Full official PDFs were not reliably retrievable in this session. [Baker McKenzie’s implementation update](https://www.bakermckenzie.com/en/insight/publications/2026/01/egypt-important-data-protection-update) corroborates the regulations; it does not prove this operator’s compliance. Egyptian counsel should check the current Arabic legislation, permissions and regulator directions.
- [European Commission: GDPR scope](https://commission.europa.eu/law/law-topic/data-protection/information-business-and-organisations/application-gdpr_en) and [EDPB: individual rights](https://www.edpb.europa.eu/sme/be-compliant/respect-individuals-rights_en): GDPR may apply when targeting people in the EEA; multilingual content warrants a scope assessment. Identity, purpose/legal basis, retention and transfer information remain material disclosures.
- [Viator’s operator cancellation overview](https://operatorresources.viator.com/viators-ranking-and-sort-overview/): a 24-hour standard is one industry benchmark, not a law or a policy binding theVtravel. The proposed journey window retains 48 hours to fit the existing notice concept while identifying the cutoff mismatch.
