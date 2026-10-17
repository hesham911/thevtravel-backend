<?php

namespace Database\Seeders;

use App\Enums\ContentStatus;
use App\Models\Testimonial;
use Database\Seeders\Concerns\SeedsPlaceholderImages;
use Illuminate\Database\Seeder;

/**
 * The Figma "Client Reviews" section (design/Home Page.png) is unfinished
 * placeholder content in the design itself — all 4 cards repeat the exact
 * same name ("Israaa Hassan") and review text, which even references an
 * unrelated product ("Kanun"/"Clever") instead of Pulvent. Rather than
 * replicate that broken copy, these are clearly-labeled placeholders the
 * client should replace with real client testimonials via the admin panel.
 *
 * Each placeholder gets a labelled placeholder avatar in its `avatar`
 * media collection (only while it has none), so the Home "Client Reviews"
 * cards render with a real, public image URL out of the box.
 */
class TestimonialsSeeder extends Seeder
{
    use SeedsPlaceholderImages;

    public function run(): void
    {
        foreach ($this->data() as $index => $data) {
            $testimonial = Testimonial::updateOrCreate(
                ['author_name' => $data['author_name']],
                [
                    'author_role' => $data['author_role'],
                    'review' => $data['review'],
                    'rating' => 5,
                    'sort_order' => $index + 1,
                    'status' => ContentStatus::Published,
                ]
            );

            $this->seedPlaceholderImage($testimonial, $data['author_name'], 'testimonial-'.($index + 1).'-avatar-placeholder.svg', 'avatar');
        }
    }

    /** @return list<array<string, mixed>> */
    private function data(): array
    {
        return [
            [
                'author_name' => 'Placeholder Client 1',
                'author_role' => ['en' => 'Replace with real client name & role', 'ar' => 'استبدل باسم ومنصب عميل حقيقي'],
                'review' => [
                    'en' => '[Placeholder review — replace with a real client testimonial about working with Pulvent.]',
                    'ar' => '[رأي مؤقت — استبدله برأي حقيقي من عميل عن التعامل مع بولفنت.]',
                ],
            ],
            [
                'author_name' => 'Placeholder Client 2',
                'author_role' => ['en' => 'Replace with real client name & role', 'ar' => 'استبدل باسم ومنصب عميل حقيقي'],
                'review' => [
                    'en' => '[Placeholder review — replace with a real client testimonial about working with Pulvent.]',
                    'ar' => '[رأي مؤقت — استبدله برأي حقيقي من عميل عن التعامل مع بولفنت.]',
                ],
            ],
            [
                'author_name' => 'Placeholder Client 3',
                'author_role' => ['en' => 'Replace with real client name & role', 'ar' => 'استبدل باسم ومنصب عميل حقيقي'],
                'review' => [
                    'en' => '[Placeholder review — replace with a real client testimonial about working with Pulvent.]',
                    'ar' => '[رأي مؤقت — استبدله برأي حقيقي من عميل عن التعامل مع بولفنت.]',
                ],
            ],
        ];
    }
}
