<?php

namespace Database\Seeders;

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use Database\Seeders\Concerns\SeedsPageMeta;
use Database\Seeders\Concerns\SeedsPlaceholderImages;
use Illuminate\Database\Seeder;

/**
 * Seeds the "Why Talk With Pulvent?" cards (page_section_items) and the
 * page-level SEO defaults for the Booking Call page — see
 * WebsiteContentDefinitions::bookingCall() for the hero / sales-meeting
 * copy and the structured meeting duration, which PageSectionSeeder
 * already writes into page_sections.data. Real copy transcribed from
 * design/Booking Call.png.
 *
 * Re-running is safe: a card row is only created while its slot (section +
 * sort_order) is empty, so admin-edited copy is never overwritten; each
 * card's icon is a labelled placeholder attached through the row's own
 * `icon_image` Spatie collection, and only while that collection is empty,
 * so an admin upload survives a re-seed. The calendar and time slots the
 * design shows are NOT seeded here — they come from the existing Booking
 * module (BookingController + the `booking_*` Settings in CmsSeeder).
 */
class BookingCallSeeder extends Seeder
{
    use SeedsPageMeta, SeedsPlaceholderImages;

    public function run(): void
    {
        $page = Page::query()->where('key', 'booking-call')->firstOrFail();

        $this->seedBookingCallMeta($page);
        $this->seedWhyTalkWithUs($page);
    }

    /** Page-level SEO for GET /api/public/pages/booking-call — see SeedsPageMeta for the blank-only guard. */
    private function seedBookingCallMeta(Page $page): void
    {
        $this->seedPageMeta($page, [
            'meta_title' => [
                'en' => 'Book a Call | Pulvent',
                'ar' => 'احجز مكالمة | Pulvent',
            ],
            'meta_description' => [
                'en' => 'Book a meeting with the Pulvent team to discuss your project, goals, and digital solution requirements.',
                'ar' => 'احجز اجتماعًا مع فريق Pulvent لمناقشة مشروعك وأهدافك واحتياجاتك للحلول الرقمية.',
            ],
        ]);
    }

    /**
     * The four "why" cards: title, description and an icon upload in the
     * row's own `icon_image` collection (ContentItemFields::ICON_IMAGE) —
     * the `icon` text slug is not used by this section, so it is left null.
     * Four is only the seed; the admin can add, reorder or remove cards.
     */
    private function seedWhyTalkWithUs(Page $page): void
    {
        $slugs = ['data-privacy', 'free-consultation', 'long-term-trust', 'credibility'];

        $items = $this->seedItems($page, 'why_talk_with_us', [
            [
                'title' => ['en' => 'Data Privacy & Security', 'ar' => 'خصوصية البيانات والأمان'],
                'description' => [
                    'en' => 'Your data is safe with us. We follow the highest security standards and protect your information with care.',
                    'ar' => 'بياناتك في أمان معنا. نتبع أعلى معايير الأمان ونحمي معلوماتك بعناية.',
                ],
            ],
            [
                'title' => ['en' => 'Free Consultation', 'ar' => 'استشارة مجانية'],
                'description' => [
                    'en' => "No cost, no commitment. We're happy to understand your needs and share our expertise – for free.",
                    'ar' => 'بدون تكلفة وبدون التزام. يسعدنا فهم احتياجاتك ومشاركة خبرتنا معك مجانًا.',
                ],
            ],
            [
                'title' => ['en' => 'Long-Term Trust & Partnership', 'ar' => 'ثقة وشراكة طويلة الأمد'],
                'description' => [
                    'en' => "We build lasting relationships. Your success is our success, and we're here for the long run.",
                    'ar' => 'نبني علاقات دائمة. نجاحك هو نجاحنا، ونحن معك على المدى الطويل.',
                ],
            ],
            [
                'title' => ['en' => 'Credibility & Transparency', 'ar' => 'المصداقية والشفافية'],
                'description' => [
                    'en' => 'Honest and clear communication. We believe in open dialogue and keeping you informed at every step.',
                    'ar' => 'تواصل صادق وواضح. نؤمن بالحوار المفتوح وإبقائك على اطلاع في كل خطوة.',
                ],
            ],
        ]);

        foreach ($items as $index => $item) {
            $this->seedPlaceholderIcon($item, $item->getTranslation('title', 'en'), "booking-why-{$slugs[$index]}-icon-placeholder.svg", 'icon_image');
        }
    }

    private function sectionOrFail(Page $page, string $sectionKey): PageSection
    {
        return PageSection::query()
            ->where('page_id', $page->id)
            ->where('section_key', $sectionKey)
            ->firstOrFail();
    }

    /**
     * Creates each card in its slot (section + sort_order) only while that
     * slot is empty — an existing row, seeded or admin-edited, is returned
     * untouched.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<PageSectionItem> The rows in the given order.
     */
    private function seedItems(Page $page, string $sectionKey, array $items): array
    {
        $section = $this->sectionOrFail($page, $sectionKey);

        $seeded = [];

        foreach ($items as $index => $item) {
            $seeded[] = PageSectionItem::firstOrCreate(
                ['page_section_id' => $section->id, 'sort_order' => $index + 1],
                array_merge($item, [
                    'page_section_id' => $section->id,
                    'sort_order' => $index + 1,
                    'icon' => null,
                    'status' => ContentStatus::Published,
                ])
            );
        }

        return $seeded;
    }
}
