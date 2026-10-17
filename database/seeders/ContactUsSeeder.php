<?php

namespace Database\Seeders;

use App\Models\Page;
use App\Models\PageSection;
use Database\Seeders\Concerns\SeedsPageMeta;
use Illuminate\Database\Seeder;

class ContactUsSeeder extends Seeder
{
    use SeedsPageMeta;

    public function run(): void
    {
        $page = Page::query()->where('key', 'contact-us')->firstOrFail();
        $legacy = $page->sections()->where('section_key', 'content')->first();
        $hero = $page->sections()->where('section_key', 'hero')->firstOrFail();
        $getInTouch = $page->sections()->where('section_key', 'get_in_touch')->firstOrFail();

        if ($legacy !== null) {
            $this->migrateLegacyEditorialContent($legacy, $hero);
            $this->migrateLegacyCoordinates($legacy, $getInTouch);
        }

        $legacyData = $legacy?->data ?? [];

        $this->seedPageMeta($page, [
            'meta_title' => $legacyData['meta_title'] ?? ['en' => 'Contact Us', 'ar' => 'اتصل بنا'],
            'meta_description' => $legacyData['meta_description'] ?? [
                'en' => "Have an idea, a challenge, or a project in mind? Tell us what you're looking for, and let's turn it into a smart digital solution.",
                'ar' => 'عندك فكرة أو تحدٍ أو مشروع في بالك؟ قولنا محتاج إيه، وهنحولها لحل رقمي ذكي.',
            ],
        ]);
    }

    private function migrateLegacyEditorialContent(PageSection $legacy, PageSection $hero): void
    {
        $legacyData = $legacy->data ?? [];
        $heroData = $hero->data ?? [];
        $oldDefaultTitle = [
            'en' => "Let's Build Something Amazing Together.",
            'ar' => 'لنبنِ شيئًا رائعًا معًا.',
        ];
        $newDefaultTitle = ['en' => "Let's Build Something", 'ar' => 'لنبنِ شيئًا'];

        $legacyTitle = $legacyData['title'] ?? null;

        if ($legacyTitle !== null
            && $legacyTitle != $oldDefaultTitle
            && in_array($heroData['title'] ?? null, [$newDefaultTitle, $oldDefaultTitle], false)) {
            $heroData['title'] = $legacyTitle;
        } elseif (($heroData['title'] ?? null) == $oldDefaultTitle) {
            $heroData['title'] = $newDefaultTitle;
        }

        $oldDefaultBody = [
            'en' => "<p>Have an idea, a challenge, or a project in mind? Tell us what you're looking for, and let's turn it into a smart digital solution.</p>",
            'ar' => '<p>عندك فكرة أو تحدٍ أو مشروع في بالك؟ قولنا محتاج إيه، وهنحولها لحل رقمي ذكي.</p>',
        ];
        $newDefaultBody = [
            'en' => "Have an idea, a challenge, or a project in mind? Tell us what you're looking for, and let's turn it into a smart digital solution.",
            'ar' => 'عندك فكرة أو تحدٍ أو مشروع في بالك؟ قولنا محتاج إيه، وهنحولها لحل رقمي ذكي.',
        ];

        $legacyBody = $legacyData['body'] ?? null;

        if ($legacyBody !== null
            && $legacyBody != $oldDefaultBody
            && in_array($heroData['body'] ?? null, [$newDefaultBody, $oldDefaultBody], false)) {
            $heroData['body'] = $legacyBody;
        } elseif (($heroData['body'] ?? null) == $oldDefaultBody) {
            $heroData['body'] = $newDefaultBody;
        }

        if ($heroData !== $hero->data) {
            $hero->update(['data' => $heroData]);
        }
    }

    private function migrateLegacyCoordinates(PageSection $legacy, PageSection $getInTouch): void
    {
        $legacyData = $legacy->data ?? [];
        $data = $getInTouch->data ?? [];

        $defaults = ['latitude' => 30.0920, 'longitude' => 31.3372];

        foreach ($defaults as $key => $default) {
            if (is_numeric($legacyData[$key] ?? null) && ($data[$key] ?? null) == $default) {
                $data[$key] = (float) $legacyData[$key];
            }
        }

        if ($data !== $getInTouch->data) {
            $getInTouch->update(['data' => $data]);
        }
    }
}
