<?php

namespace Database\Seeders;

use App\Enums\ContentStatus;
use App\Models\Project;
use Database\Seeders\Concerns\SeedsPlaceholderImages;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Real copy transcribed from the Figma design (design/Projects.png) — the
 * design repeats the same 3 portfolio pieces as visual filler; this seeds
 * the 3 unique real projects, all featured (shown on both the Projects page
 * and Home's "Our Work" section). Arabic is a professional translation of
 * the English design copy (the Figma source is English-only).
 *
 * `is_featured` is the Home selection flag: the public Home page shows up to
 * four published, featured projects in sort order, so an admin picks what
 * appears on Home from the Projects dashboard. The design's device mockups
 * aren't available as assets, so each project gets a labelled placeholder
 * `cover` (only while it has none — an admin upload survives a re-seed).
 */
class ProjectsSeeder extends Seeder
{
    use SeedsPlaceholderImages;

    public function run(): void
    {
        foreach ($this->data() as $index => $data) {
            $project = Project::updateOrCreate(
                ['client_name' => $data['client_name']],
                [
                    'slug' => Str::slug($data['client_name']),
                    'title' => $data['title'],
                    'description' => $data['description'],
                    'is_featured' => true,
                    'sort_order' => $index + 1,
                    'status' => ContentStatus::Published,
                ]
            );

            $this->seedPlaceholderImage($project, $data['client_name'], Str::slug($data['client_name']).'-cover-placeholder.svg', 'cover');
        }
    }

    /** @return list<array<string, mixed>> */
    private function data(): array
    {
        return [
            [
                'client_name' => 'Kanun Network',
                'title' => [
                    'en' => 'Redefining Legal Learning with a Modern Digital Platform',
                    'ar' => 'إعادة تعريف التعلم القانوني بمنصة رقمية حديثة',
                ],
                'description' => [
                    'en' => 'A complete digital ecosystem that connects legal professionals, instructors, and students through seamless learning experiences across web and mobile.',
                    'ar' => 'نظام رقمي متكامل يربط المتخصصين القانونيين والمدربين والطلاب من خلال تجارب تعليمية سلسة عبر الويب والموبايل.',
                ],
            ],
            [
                'client_name' => 'GIZ Platform',
                'title' => [
                    'en' => 'Empowering Farmers With Knowledge for a Sustainable Agricultural Future',
                    'ar' => 'تمكين المزارعين بالمعرفة من أجل مستقبل زراعي مستدام',
                ],
                'description' => [
                    'en' => 'A digital educational and awareness platform, developed in collaboration with GIZ and the Ministry of Water Resources and Irrigation, to support farmers with proper irrigation practices, conserve water resources, and monitor the implementation of field activities through an integrated digital experience.',
                    'ar' => 'منصة رقمية تعليمية وتوعوية، تم تطويرها بالتعاون مع GIZ ووزارة الموارد المائية والري، لدعم المزارعين بممارسات الري السليمة، والحفاظ على الموارد المائية، ومتابعة تنفيذ الأنشطة الميدانية من خلال تجربة رقمية متكاملة.',
                ],
            ],
            [
                'client_name' => 'ATRA Agencies',
                'title' => [
                    'en' => 'Integrated Agricultural Solutions From Manufacturing to Supply',
                    'ar' => 'حلول زراعية متكاملة من التصنيع إلى التوريد',
                ],
                'description' => [
                    'en' => 'ATRA is a specialized company in manufacturing and importing agricultural products, providing high-quality solutions for farmers, businesses, and distributors through a reliable supply network and extensive market expertise.',
                    'ar' => 'أترا شركة متخصصة في تصنيع واستيراد المنتجات الزراعية، تقدم حلولاً عالية الجودة للمزارعين والشركات والموزعين من خلال شبكة توريد موثوقة وخبرة سوقية واسعة.',
                ],
            ],
        ];
    }
}
