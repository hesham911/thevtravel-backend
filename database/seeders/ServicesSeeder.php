<?php

namespace Database\Seeders;

use App\Enums\ContentStatus;
use App\Models\Service;
use App\Models\ServiceCategory;
use Database\Seeders\Concerns\SeedsPlaceholderImages;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Real copy transcribed from the Figma design (design/Services.png and
 * design/Services(1-3).png) — 4 categories, each with its subservices,
 * descriptions, and bullet features. Arabic is a professional translation
 * of the English design copy (the Figma source is English-only).
 *
 * Categories are also the Home hero slider's only data source
 * (HeroSlideResource), and every slide needs an image — so each category
 * gets a generated, clearly-labelled dev placeholder in its `image` media
 * collection, but only while it has no image at all: an admin upload is
 * never replaced on a re-run. Every Service gets the same treatment for the
 * image its block shows on the Services page (ServiceResource.image_url):
 * the design has real artwork we don't have as assets, so a labelled
 * placeholder is attached to the service's own `image` collection (the one
 * the Services dashboard uploads to), only while it is empty.
 *
 * The Services page's own editorial content (hero, "Ready to Build", SEO
 * meta) is seeded by ServicesPageSeeder — this seeder owns only the
 * business records, so it can run on its own without the CMS pages.
 */
class ServicesSeeder extends Seeder
{
    use SeedsPlaceholderImages;

    public function run(): void
    {
        foreach ($this->data() as $categoryIndex => $categoryData) {
            $category = ServiceCategory::updateOrCreate(
                ['key' => $categoryData['key']],
                [
                    'name' => $categoryData['name'],
                    'sort_order' => $categoryIndex + 1,
                    'status' => ContentStatus::Published,
                ]
            );

            $this->seedPlaceholderImage($category, $category->getTranslation('name', 'en'), "{$category->key}-placeholder.svg");

            foreach ($categoryData['services'] as $serviceIndex => $serviceData) {
                $service = Service::updateOrCreate(
                    [
                        'service_category_id' => $category->id,
                        'sort_order' => $serviceIndex + 1,
                    ],
                    [
                        'service_category_id' => $category->id,
                        'title' => $serviceData['title'],
                        'description' => $serviceData['description'],
                        'features' => $serviceData['features'],
                        'sort_order' => $serviceIndex + 1,
                        'status' => ContentStatus::Published,
                    ]
                );

                $title = $service->getTranslation('title', 'en');

                $this->seedPlaceholderImage($service, $title, "{$category->key}-".Str::slug($title).'-placeholder.svg');
            }
        }
    }

    /** @return list<array<string, mixed>> */
    private function data(): array
    {
        return [
            [
                'key' => 'technology-solutions',
                'name' => ['en' => 'Technology Solutions', 'ar' => 'الحلول التقنية'],
                'services' => [
                    [
                        'title' => ['en' => 'Web & Mobile Development', 'ar' => 'تطوير الويب والموبايل'],
                        'description' => [
                            'en' => 'Pulvent build responsive web and mobile applications designed around your business goals, users, and long-term growth.',
                            'ar' => 'تبني بولفنت تطبيقات ويب وموبايل متجاوبة مصممة حول أهداف عملك ومستخدميك ونموك على المدى الطويل.',
                        ],
                        'features' => [
                            'en' => ['Responsive Web Applications', 'Custom Mobile Solutions', 'Scalable & Secure Development'],
                            'ar' => ['تطبيقات ويب متجاوبة', 'حلول موبايل مخصصة', 'تطوير قابل للتوسع وآمن'],
                        ],
                    ],
                    [
                        'title' => ['en' => 'Workflow Automation', 'ar' => 'أتمتة سير العمل'],
                        'description' => [
                            'en' => 'Pulvent automate repetitive business processes to improve productivity, reduce manual effort, and make operations more efficient.',
                            'ar' => 'تعمل بولفنت على أتمتة العمليات التجارية المتكررة لتحسين الإنتاجية وتقليل الجهد اليدوي وجعل العمليات أكثر كفاءة.',
                        ],
                        'features' => [
                            'en' => ['Process Automation', 'Workflow Integration', 'Productivity Optimization'],
                            'ar' => ['أتمتة العمليات', 'دمج سير العمل', 'تحسين الإنتاجية'],
                        ],
                    ],
                    [
                        'title' => ['en' => 'ERP & CRM', 'ar' => 'أنظمة تخطيط الموارد وإدارة علاقات العملاء'],
                        'description' => [
                            'en' => 'Pulvent implement integrated business systems that help you manage customers, operations, and internal processes from one place.',
                            'ar' => 'تنفذ بولفنت أنظمة أعمال متكاملة تساعدك على إدارة العملاء والعمليات والإجراءات الداخلية من مكان واحد.',
                        ],
                        'features' => [
                            'en' => ['Business Process Management', 'Customer Relationship Management', 'Centralized Business Data'],
                            'ar' => ['إدارة العمليات التجارية', 'إدارة علاقات العملاء', 'مركزية بيانات الأعمال'],
                        ],
                    ],
                    [
                        'title' => ['en' => 'Network Implementation', 'ar' => 'تنفيذ الشبكات'],
                        'description' => [
                            'en' => 'We design and implement reliable network infrastructures that provide secure connectivity and smooth communication across your organization.',
                            'ar' => 'نصمم وننفذ بنى تحتية شبكية موثوقة توفر اتصالاً آمناً وتواصلاً سلساً عبر مؤسستك.',
                        ],
                        'features' => [
                            'en' => ['Network Design & Setup', 'Secure Connectivity', 'Infrastructure Management'],
                            'ar' => ['تصميم وإعداد الشبكات', 'اتصال آمن', 'إدارة البنية التحتية'],
                        ],
                    ],
                    [
                        'title' => ['en' => 'Systems Administration', 'ar' => 'إدارة الأنظمة'],
                        'description' => [
                            'en' => 'We manage and maintain your IT systems to ensure stability, security, and reliable day-to-day performance.',
                            'ar' => 'ندير ونصون أنظمة تقنية المعلومات لديك لضمان الاستقرار والأمان وأداء يومي موثوق.',
                        ],
                        'features' => [
                            'en' => ['System Monitoring', 'Security & Maintenance', 'Technical Troubleshooting'],
                            'ar' => ['مراقبة الأنظمة', 'الأمان والصيانة', 'استكشاف الأعطال وإصلاحها'],
                        ],
                    ],
                    [
                        'title' => ['en' => 'IT Outsourcing', 'ar' => 'الاستعانة بمصادر خارجية لتقنية المعلومات'],
                        'description' => [
                            'en' => 'We provide flexible IT expertise and technical support to help businesses manage their technology without the complexity of a full in-house team.',
                            'ar' => 'نوفر خبرة تقنية مرنة ودعماً فنياً يساعد الشركات على إدارة تقنياتها دون تعقيد بناء فريق داخلي كامل.',
                        ],
                        'features' => [
                            'en' => ['Technical Support', 'IT Infrastructure Management', 'Dedicated IT Expertise'],
                            'ar' => ['الدعم الفني', 'إدارة البنية التحتية التقنية', 'خبرة تقنية مخصصة'],
                        ],
                    ],
                    [
                        'title' => ['en' => 'Cloud & Hosting', 'ar' => 'الحوسبة السحابية والاستضافة'],
                        'description' => [
                            'en' => 'We provide secure and scalable cloud and hosting environments that keep your applications, systems, and data accessible and reliable.',
                            'ar' => 'نوفر بيئات سحابية واستضافة آمنة وقابلة للتوسع تحافظ على إتاحة وموثوقية تطبيقاتك وأنظمتك وبياناتك.',
                        ],
                        'features' => [
                            'en' => ['Cloud Infrastructure', 'Secure Hosting', 'Scalable Resources'],
                            'ar' => ['بنية تحتية سحابية', 'استضافة آمنة', 'موارد قابلة للتوسع'],
                        ],
                    ],
                    [
                        'title' => ['en' => 'VoIP Solutions', 'ar' => 'حلول الاتصال عبر الإنترنت'],
                        'description' => [
                            'en' => 'We deliver modern Internet-based communication solutions that help businesses improve accessibility while reducing communication costs.',
                            'ar' => 'نقدم حلول اتصال حديثة عبر الإنترنت تساعد الشركات على تحسين إمكانية الوصول مع خفض تكاليف الاتصال.',
                        ],
                        'features' => [
                            'en' => ['Business Voice Systems', 'Call Management', 'Flexible Communication'],
                            'ar' => ['أنظمة اتصال صوتي للأعمال', 'إدارة المكالمات', 'اتصال مرن'],
                        ],
                    ],
                    [
                        // Listed on the Home page's Technology Solutions card (design/Home
                        // Page.png) but never elaborated on the Services page itself — copy
                        // below is ours, added with the client's approval to close the gap.
                        'title' => ['en' => 'AI Solutions', 'ar' => 'حلول الذكاء الاصطناعي'],
                        'description' => [
                            'en' => 'We build practical AI-powered features and automations that help businesses work smarter, from intelligent data processing to AI-assisted decision-making.',
                            'ar' => 'نبني ميزات وأتمتة مدعومة بالذكاء الاصطناعي تساعد الشركات على العمل بذكاء أكبر، من معالجة البيانات الذكية إلى دعم اتخاذ القرار بالذكاء الاصطناعي.',
                        ],
                        'features' => [
                            'en' => ['AI-Powered Automation', 'Intelligent Data Processing', 'AI-Assisted Decision Making'],
                            'ar' => ['أتمتة مدعومة بالذكاء الاصطناعي', 'معالجة بيانات ذكية', 'دعم اتخاذ القرار بالذكاء الاصطناعي'],
                        ],
                    ],
                ],
            ],
            [
                'key' => 'digital-marketing',
                'name' => ['en' => 'Digital Marketing', 'ar' => 'التسويق الرقمي'],
                'services' => [
                    [
                        'title' => ['en' => 'Multi-Channel Media Buying', 'ar' => 'شراء الوسائط متعددة القنوات'],
                        'description' => [
                            'en' => 'Pulvent plan and optimize paid campaigns across multiple digital platforms to connect your brand with the right audience.',
                            'ar' => 'تخطط بولفنت وتحسّن الحملات المدفوعة عبر منصات رقمية متعددة لربط علامتك التجارية بالجمهور المناسب.',
                        ],
                        'features' => [
                            'en' => ['Audience Targeting', 'Campaign Optimization', 'Performance Tracking'],
                            'ar' => ['استهداف الجمهور', 'تحسين الحملات', 'تتبع الأداء'],
                        ],
                    ],
                    [
                        'title' => ['en' => 'Content & Moderation', 'ar' => 'المحتوى والإشراف'],
                        'description' => [
                            'en' => 'Pulvent create and manage engaging digital content while maintaining a consistent and positive presence across your online channels.',
                            'ar' => 'تنشئ بولفنت وتدير محتوى رقمياً جذاباً مع الحفاظ على حضور متسق وإيجابي عبر قنواتك الرقمية.',
                        ],
                        'features' => [
                            'en' => ['Content Creation & Management', 'Community Moderation', 'Brand Consistency'],
                            'ar' => ['إنشاء وإدارة المحتوى', 'الإشراف على المجتمع', 'اتساق العلامة التجارية'],
                        ],
                    ],
                    [
                        'title' => ['en' => 'Marketing Analytics', 'ar' => 'تحليلات التسويق'],
                        'description' => [
                            'en' => 'Pulvent analyze campaign and audience data to measure performance and turn marketing activity into actionable business insights.',
                            'ar' => 'تحلل بولفنت بيانات الحملات والجمهور لقياس الأداء وتحويل النشاط التسويقي إلى رؤى عملية للأعمال.',
                        ],
                        'features' => [
                            'en' => ['Campaign Performance', 'Audience Insights', 'Data-Driven Decisions'],
                            'ar' => ['أداء الحملات', 'رؤى الجمهور', 'قرارات مبنية على البيانات'],
                        ],
                    ],
                    [
                        'title' => ['en' => 'Mobile Attribution', 'ar' => 'إسناد الموبايل'],
                        'description' => [
                            'en' => 'Pulvent track the mobile customer journey from the first interaction to conversion to understand which channels drive real results.',
                            'ar' => 'تتابع بولفنت رحلة العميل على الموبايل من أول تفاعل وحتى التحويل لفهم القنوات التي تحقق نتائج حقيقية.',
                        ],
                        'features' => [
                            'en' => ['User Journey Tracking', 'Campaign Attribution', 'Conversion Measurement'],
                            'ar' => ['تتبع رحلة المستخدم', 'إسناد الحملات', 'قياس التحويلات'],
                        ],
                    ],
                ],
            ],
            [
                'key' => 'data-business-intelligence',
                'name' => ['en' => 'Data & Business Intelligence', 'ar' => 'البيانات وذكاء الأعمال'],
                'services' => [
                    [
                        'title' => ['en' => 'Data Processing', 'ar' => 'معالجة البيانات'],
                        'description' => [
                            'en' => 'Pulvent transform raw and unstructured data into accurate, organized information that can support analysis and business decisions.',
                            'ar' => 'تحوّل بولفنت البيانات الخام وغير المنظمة إلى معلومات دقيقة ومنظمة تدعم التحليل وقرارات الأعمال.',
                        ],
                        'features' => [
                            'en' => ['Data Collection & Cleaning', 'Data Transformation', 'Data Quality Management'],
                            'ar' => ['جمع وتنظيف البيانات', 'تحويل البيانات', 'إدارة جودة البيانات'],
                        ],
                    ],
                    [
                        'title' => ['en' => 'Visual Storytelling', 'ar' => 'السرد المرئي'],
                        'description' => [
                            'en' => 'Pulvent turn complex data into clear and engaging visual stories that make important insights easier to understand and communicate.',
                            'ar' => 'تحوّل بولفنت البيانات المعقدة إلى قصص مرئية واضحة وجذابة تجعل الرؤى المهمة أسهل فهماً وتوصيلاً.',
                        ],
                        'features' => [
                            'en' => ['Data Storytelling', 'Insight Visualization', 'Clear Information Design'],
                            'ar' => ['سرد البيانات', 'تصور الرؤى', 'تصميم معلومات واضح'],
                        ],
                    ],
                    [
                        'title' => ['en' => 'Dashboards', 'ar' => 'لوحات المعلومات'],
                        'description' => [
                            'en' => 'Pulvent create interactive dashboards that bring important business metrics together into a clear and easy-to-monitor view.',
                            'ar' => 'تنشئ بولفنت لوحات معلومات تفاعلية تجمع مؤشرات الأعمال المهمة في عرض واضح وسهل المتابعة.',
                        ],
                        'features' => [
                            'en' => ['KPI Monitoring', 'Interactive Reporting', 'Real-Time Insights'],
                            'ar' => ['متابعة مؤشرات الأداء', 'تقارير تفاعلية', 'رؤى لحظية'],
                        ],
                    ],
                    [
                        'title' => ['en' => 'Power BI', 'ar' => 'باور بي آي'],
                        'description' => [
                            'en' => 'Pulvent build customized Power BI solutions that transform business data into interactive reports and actionable insights.',
                            'ar' => 'تبني بولفنت حلول Power BI مخصصة تحوّل بيانات الأعمال إلى تقارير تفاعلية ورؤى قابلة للتنفيذ.',
                        ],
                        'features' => [
                            'en' => ['Interactive Power BI Reports', 'Business Performance Analysis', 'Automated Reporting'],
                            'ar' => ['تقارير Power BI تفاعلية', 'تحليل أداء الأعمال', 'تقارير آلية'],
                        ],
                    ],
                    [
                        'title' => ['en' => 'Tableau', 'ar' => 'تابلو'],
                        'description' => [
                            'en' => 'Pulvent transform complex datasets into interactive Tableau visualizations that help teams explore trends and discover meaningful insights.',
                            'ar' => 'تحوّل بولفنت مجموعات البيانات المعقدة إلى تصورات Tableau تفاعلية تساعد الفرق على استكشاف الاتجاهات واكتشاف رؤى مهمة.',
                        ],
                        'features' => [
                            'en' => ['Interactive Visualizations', 'Data Exploration', 'Insight Discovery'],
                            'ar' => ['تصورات تفاعلية', 'استكشاف البيانات', 'اكتشاف الرؤى'],
                        ],
                    ],
                    [
                        'title' => ['en' => 'Business Intelligence', 'ar' => 'ذكاء الأعمال'],
                        'description' => [
                            'en' => 'We turn data from multiple business sources into meaningful insights that support smarter strategic and operational decisions.',
                            'ar' => 'نحوّل البيانات من مصادر الأعمال المتعددة إلى رؤى ذات معنى تدعم قرارات استراتيجية وتشغيلية أذكى.',
                        ],
                        'features' => [
                            'en' => ['Data Integration', 'Performance Insights', 'Strategic Decision Support'],
                            'ar' => ['تكامل البيانات', 'رؤى الأداء', 'دعم القرار الاستراتيجي'],
                        ],
                    ],
                ],
            ],
            [
                'key' => 'design-digital-experience',
                'name' => ['en' => 'Design & Digital Experience', 'ar' => 'التصميم والتجربة الرقمية'],
                'services' => [
                    [
                        'title' => ['en' => 'Visual Identity', 'ar' => 'الهوية البصرية'],
                        'description' => [
                            'en' => "Pulvent create distinctive visual identities that communicate your brand's personality and build a consistent presence across digital touchpoints.",
                            'ar' => 'تصمم بولفنت هويات بصرية مميزة تعبّر عن شخصية علامتك التجارية وتبني حضوراً متسقاً عبر نقاط التواصل الرقمية.',
                        ],
                        'features' => [
                            'en' => ['Brand Identity Design', 'Visual Guidelines', 'Consistent Brand Experience'],
                            'ar' => ['تصميم هوية العلامة التجارية', 'إرشادات بصرية', 'تجربة علامة تجارية متسقة'],
                        ],
                    ],
                    [
                        'title' => ['en' => 'UX Research & Redesign', 'ar' => 'أبحاث تجربة المستخدم وإعادة التصميم'],
                        'description' => [
                            'en' => 'Pulvent study user behavior and pain points to identify opportunities and redesign digital experiences around real user needs.',
                            'ar' => 'تدرس بولفنت سلوك المستخدمين ونقاط الألم لتحديد الفرص وإعادة تصميم التجارب الرقمية حول الاحتياجات الحقيقية للمستخدمين.',
                        ],
                        'features' => [
                            'en' => ['User Research', 'Experience Analysis', 'Research-Driven Redesign'],
                            'ar' => ['أبحاث المستخدم', 'تحليل التجربة', 'إعادة تصميم مبنية على الأبحاث'],
                        ],
                    ],
                    [
                        'title' => ['en' => 'UI/UX', 'ar' => 'تصميم واجهات وتجربة المستخدم'],
                        'description' => [
                            'en' => 'Pulvent design intuitive digital products that combine usability, visual consistency, and business objectives into seamless user experiences.',
                            'ar' => 'تصمم بولفنت منتجات رقمية سهلة الاستخدام تجمع بين سهولة الاستخدام والاتساق البصري وأهداف العمل في تجربة مستخدم سلسة.',
                        ],
                        'features' => [
                            'en' => ['User Experience Design', 'Interface Design', 'Design Systems'],
                            'ar' => ['تصميم تجربة المستخدم', 'تصميم الواجهات', 'أنظمة التصميم'],
                        ],
                    ],
                    [
                        'title' => ['en' => 'Prototyping', 'ar' => 'النماذج الأولية'],
                        'description' => [
                            'en' => 'Pulvent turn ideas into interactive prototypes that allow teams to visualize, test, and validate digital experiences before development.',
                            'ar' => 'تحوّل بولفنت الأفكار إلى نماذج أولية تفاعلية تتيح للفرق تصور واختبار والتحقق من التجارب الرقمية قبل التطوير.',
                        ],
                        'features' => [
                            'en' => ['Interactive Prototypes', 'User Flow Validation', 'Pre-Development Testing'],
                            'ar' => ['نماذج أولية تفاعلية', 'التحقق من مسار المستخدم', 'اختبار ما قبل التطوير'],
                        ],
                    ],
                ],
            ],
        ];
    }
}
