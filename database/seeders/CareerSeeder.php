<?php

namespace Database\Seeders;

use App\Enums\EmploymentType;
use App\Enums\JobStatus;
use App\Enums\WorkType;
use App\Models\JobPosting;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Real job titles/badges transcribed from the Figma design
 * (design/Career.png, design/Career(1).png). The design's own company-about
 * and job-description text is literal Lorem Ipsum, and the list card blurbs
 * ("Pulvent is looking for Customer Manager...") don't match any of the
 * listed titles — both are placeholder/copy-paste artifacts in the source,
 * so this seeder writes real, on-brand copy for each role instead of
 * reproducing that broken text (the one exception is the Minimum/Preferred
 * Qualifications on the UI/UX Designer posting, which are real and are kept
 * as designed, deduplicated and with the "for UX the and users" typo fixed).
 */
class CareerSeeder extends Seeder
{
    private const COMPANY_ABOUT = [
        'en' => 'Pulvent is a team of creators, strategists, and technologists focused on solving real business challenges through technology and digital innovation. We combine software development, design, marketing, and analytics to help businesses grow, adapt, and move forward.',
        'ar' => 'بولفنت فريق من المبدعين والاستراتيجيين والتقنيين يركز على حل تحديات الأعمال الحقيقية من خلال التقنية والابتكار الرقمي. نجمع بين تطوير البرمجيات والتصميم والتسويق والتحليلات لمساعدة الشركات على النمو والتكيف والمضي قدمًا.',
    ];

    public function run(): void
    {
        foreach ($this->data() as $index => $data) {
            JobPosting::updateOrCreate(
                ['slug' => $data['slug']],
                [
                    'title' => $data['title'],
                    'location' => ['en' => 'Cairo, Egypt', 'ar' => 'القاهرة، مصر'],
                    'work_type' => $data['work_type'],
                    'employment_type' => EmploymentType::FullTime,
                    'company_about' => self::COMPANY_ABOUT,
                    'description' => $data['description'],
                    'min_qualifications' => $data['min_qualifications'],
                    'preferred_qualifications' => $data['preferred_qualifications'],
                    'status' => JobStatus::Open,
                    'posted_at' => now()->subDays($index * 3),
                    'sort_order' => $index + 1,
                ]
            );
        }
    }

    /** @return list<array<string, mixed>> */
    private function data(): array
    {
        return [
            [
                'slug' => Str::slug('Senior UI/UX Designer'),
                'title' => ['en' => 'Hiring Senior UI/UX Designer', 'ar' => 'مطلوب مصمم UI/UX أول'],
                'work_type' => WorkType::Onsite,
                'description' => [
                    'en' => "We're looking for a Senior UI/UX Designer to join our Design & Digital Experience team. You'll lead the end-to-end design process for web and mobile products, from research and wireframing to high-fidelity prototypes, working closely with developers and product stakeholders to deliver seamless user experiences.",
                    'ar' => 'نبحث عن مصمم UI/UX أول للانضمام لفريق التصميم والتجربة الرقمية لدينا. هتقود عملية التصميم من الألف للياء لمنتجات الويب والموبايل، من البحث والـ wireframing وحتى النماذج عالية الدقة، بالتعاون مع فريق التطوير وأصحاب المصلحة لتقديم تجربة مستخدم سلسة.',
                ],
                'min_qualifications' => [
                    'en' => [
                        "Bachelor's degree in Design or a related field, or equivalent practical experience",
                        '7+ years of experience as a UX or Interaction Designer',
                        'Strong portfolio demonstrating end-to-end product design work',
                    ],
                    'ar' => [
                        'بكالوريوس في التصميم أو مجال ذي صلة، أو خبرة عملية معادلة',
                        'خبرة 7 سنوات على الأقل كمصمم UX أو تفاعل',
                        'بورتفوليو قوي يوضح العمل على تصميم المنتج من الألف للياء',
                    ],
                ],
                'preferred_qualifications' => [
                    'en' => ['Strong collaboration and presentation skills', 'Excellent leadership, communication and teamwork skills'],
                    'ar' => ['مهارات تعاون وعرض قوية', 'مهارات قيادة وتواصل وعمل جماعي ممتازة'],
                ],
            ],
            [
                'slug' => Str::slug('Senior Backend Developer'),
                'title' => ['en' => 'Hiring Senior Backend Developer', 'ar' => 'مطلوب مطور Backend أول'],
                'work_type' => WorkType::Remote,
                'description' => [
                    'en' => "We're looking for a Senior Backend Developer to design and build scalable, secure server-side systems that power our clients' web and mobile products. You'll work across the full backend lifecycle — from API design to deployment — collaborating closely with frontend and DevOps teams.",
                    'ar' => 'نبحث عن مطور Backend أول لتصميم وبناء أنظمة خادم قابلة للتوسع وآمنة تشغّل منتجات عملائنا على الويب والموبايل. هتشتغل على دورة حياة الـ backend بالكامل — من تصميم الـ API لحد النشر — بالتعاون مع فرق الفرونت إند والـ DevOps.',
                ],
                'min_qualifications' => [
                    'en' => [
                        "Bachelor's degree in Computer Science or a related field, or equivalent practical experience",
                        '5+ years of experience building production backend systems (PHP/Laravel, Node.js, or similar)',
                        'Solid understanding of relational databases and API design',
                    ],
                    'ar' => [
                        'بكالوريوس في علوم الحاسب أو مجال ذي صلة، أو خبرة عملية معادلة',
                        'خبرة 5 سنوات على الأقل في بناء أنظمة backend حقيقية (PHP/Laravel أو Node.js أو ما شابه)',
                        'فهم جيد لقواعد البيانات العلائقية وتصميم الـ API',
                    ],
                ],
                'preferred_qualifications' => [
                    'en' => ['Experience with cloud infrastructure (AWS, GCP, or Azure)', 'Familiarity with CI/CD pipelines and containerization'],
                    'ar' => ['خبرة في البنية التحتية السحابية (AWS أو GCP أو Azure)', 'معرفة بأنظمة CI/CD والحاويات (containerization)'],
                ],
            ],
            [
                'slug' => Str::slug('Senior Frontend Developer'),
                'title' => ['en' => 'Hiring Senior Frontend Developer', 'ar' => 'مطلوب مطور Frontend أول'],
                'work_type' => WorkType::Hybrid,
                'description' => [
                    'en' => "We're looking for a Senior Frontend Developer to build fast, accessible, and pixel-perfect interfaces for our clients' web products. You'll turn designs into responsive, high-quality code and help shape our frontend architecture and best practices.",
                    'ar' => 'نبحث عن مطور Frontend أول لبناء واجهات سريعة وسهلة الوصول ودقيقة التفاصيل لمنتجات عملائنا. هتحول التصميمات لكود متجاوب وعالي الجودة وتساهم في تطوير معمارية الفرونت إند وأفضل الممارسات.',
                ],
                'min_qualifications' => [
                    'en' => [
                        "Bachelor's degree in Computer Science or a related field, or equivalent practical experience",
                        '5+ years of experience with modern JavaScript frameworks (React, Vue, or similar)',
                        'Strong eye for detail and experience translating designs into pixel-perfect UI',
                    ],
                    'ar' => [
                        'بكالوريوس في علوم الحاسب أو مجال ذي صلة، أو خبرة عملية معادلة',
                        'خبرة 5 سنوات على الأقل مع أطر JavaScript الحديثة (React أو Vue أو ما شابه)',
                        'دقة عالية في التفاصيل وخبرة في تحويل التصميمات لواجهات مطابقة تمامًا',
                    ],
                ],
                'preferred_qualifications' => [
                    'en' => ['Experience with TypeScript', 'Familiarity with performance optimization and accessibility standards'],
                    'ar' => ['خبرة في TypeScript', 'معرفة بتحسين الأداء ومعايير إمكانية الوصول'],
                ],
            ],
        ];
    }
}
