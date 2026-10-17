<?php

namespace Tests\Feature\Landing;

use App\Enums\ContentStatus;
use App\Models\Testimonial;
use Database\Seeders\TestimonialsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TestimonialTest extends TestCase
{
    use RefreshDatabase;

    public function test_factory_creates_valid_testimonial(): void
    {
        $testimonial = Testimonial::factory()->create();

        $this->assertDatabaseHas('testimonials', ['id' => $testimonial->id]);
        $this->assertNotEmpty($testimonial->getTranslation('review', 'en'));
    }

    public function test_review_is_translatable(): void
    {
        $testimonial = Testimonial::factory()->create([
            'review' => ['en' => 'Great work.', 'ar' => 'عمل رائع.'],
        ]);

        $this->assertSame('Great work.', $testimonial->fresh()->getTranslation('review', 'en'));
        $this->assertSame('عمل رائع.', $testimonial->fresh()->getTranslation('review', 'ar'));
    }

    public function test_rating_is_cast_to_integer(): void
    {
        $testimonial = Testimonial::factory()->create(['rating' => 4]);

        $this->assertIsInt($testimonial->fresh()->rating);
        $this->assertSame(4, $testimonial->fresh()->rating);
    }

    public function test_status_is_cast_to_enum(): void
    {
        $testimonial = Testimonial::factory()->create(['status' => ContentStatus::Draft]);

        $this->assertInstanceOf(ContentStatus::class, $testimonial->fresh()->status);
        $this->assertSame(ContentStatus::Draft, $testimonial->fresh()->status);
    }

    public function test_published_scope_excludes_draft(): void
    {
        Testimonial::factory()->create(['status' => ContentStatus::Published]);
        Testimonial::factory()->draft()->create();

        $this->assertSame(1, Testimonial::published()->count());
    }

    public function test_ordered_scope_sorts_by_sort_order(): void
    {
        Testimonial::factory()->create(['author_name' => 'Second', 'sort_order' => 2]);
        Testimonial::factory()->create(['author_name' => 'First', 'sort_order' => 1]);

        $testimonials = Testimonial::ordered()->get();

        $this->assertSame('First', $testimonials->first()->author_name);
        $this->assertSame('Second', $testimonials->last()->author_name);
    }

    public function test_soft_deletes_are_supported(): void
    {
        $testimonial = Testimonial::factory()->create();

        $testimonial->delete();

        $this->assertSoftDeleted('testimonials', ['id' => $testimonial->id]);
    }

    public function test_seeder_creates_placeholder_testimonials(): void
    {
        $this->seed(TestimonialsSeeder::class);

        $this->assertSame(3, Testimonial::count());
    }

    public function test_seeder_is_idempotent(): void
    {
        $this->seed(TestimonialsSeeder::class);
        $countBefore = Testimonial::count();

        $this->seed(TestimonialsSeeder::class);
        $countAfter = Testimonial::count();

        $this->assertSame($countBefore, $countAfter);
    }
}
