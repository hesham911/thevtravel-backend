<?php

namespace Tests\Feature\Cms;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Filament\Resources\TestimonialResource\Pages\CreateTestimonial;
use App\Filament\Resources\TestimonialResource\Pages\EditTestimonial;
use App\Models\Admin;
use App\Models\Testimonial;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Testimonials → Create / Edit: the English and Arabic review fields are
 * capped at 140 characters (not bytes) and each may only contain its own
 * script, digits, spaces and punctuation. Required/optional status of the
 * two fields is unchanged.
 */
class TestimonialReviewValidationTest extends TestCase
{
    use RefreshDatabase;

    private const VALID_EN = 'Example Site delivered the project on time, and the overall experience was excellent.';

    private const VALID_AR = 'الخدمة ممتازة، وتم تنفيذ المشروع في الوقت المحدد.';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('filament_public');
        $this->seed(RolesPermissionsSeeder::class);
    }

    private function superAdmin(): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::SuperAdmin,
            'password' => Hash::make('password'),
        ]);
        $admin->assignRole('super_admin');

        return $admin;
    }

    private function create(): Testable
    {
        return Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(CreateTestimonial::class)
            ->assertOk();
    }

    private function edit(Testimonial $testimonial): Testable
    {
        return Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditTestimonial::class, ['record' => $testimonial->getRouteKey()])
            ->assertOk();
    }

    /**
     * @return array<string, mixed>
     */
    private function validData(array $overrides = []): array
    {
        return array_merge([
            'author_name' => 'Sara Ahmed',
            'rating' => 5,
            'status' => 'published',
            'sort_order' => 0,
            'review.en' => self::VALID_EN,
            'review.ar' => self::VALID_AR,
        ], $overrides);
    }

    // ── Review (English) ───────────────────────────────────────────────────

    public function test_english_review_of_exactly_140_characters_is_accepted(): void
    {
        $review = str_repeat('a', 140);

        $this->create()
            ->fillForm($this->validData(['review.en' => $review]))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame($review, Testimonial::query()->firstOrFail()->getTranslation('review', 'en'));
    }

    public function test_english_review_over_140_characters_is_rejected_with_a_clear_message(): void
    {
        $this->create()
            ->fillForm($this->validData(['review.en' => str_repeat('a', 141)]))
            ->call('create')
            ->assertHasFormErrors(['review.en' => 'max'])
            ->assertSee(__('admin.cms.field_review_en_max_error'));

        $this->assertDatabaseCount('testimonials', 0);
    }

    public function test_english_review_containing_arabic_is_rejected_with_a_clear_message(): void
    {
        $this->create()
            ->fillForm($this->validData(['review.en' => 'Great experience with Example Site ممتاز جداً']))
            ->call('create')
            ->assertHasFormErrors(['review.en' => 'regex'])
            ->assertSee(__('admin.cms.field_review_en_charset_error'));
    }

    public function test_english_review_containing_accented_latin_letters_is_rejected(): void
    {
        $this->create()
            ->fillForm($this->validData(['review.en' => 'Très good experience with Example Site']))
            ->call('create')
            ->assertHasFormErrors(['review.en' => 'regex']);
    }

    public function test_english_review_with_letters_digits_spaces_and_punctuation_is_accepted(): void
    {
        $review = "Rated 10/10: 'fast', \"reliable\" - (really); on time, yes!";

        $this->create()
            ->fillForm($this->validData(['review.en' => $review]))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame($review, Testimonial::query()->firstOrFail()->getTranslation('review', 'en'));
    }

    // ── Review (Arabic) ────────────────────────────────────────────────────

    public function test_arabic_review_of_exactly_140_characters_is_accepted(): void
    {
        // 140 characters, 280 bytes: the limit must count characters, not bytes.
        $review = str_repeat('ب', 140);

        $this->create()
            ->fillForm($this->validData(['review.ar' => $review]))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame($review, Testimonial::query()->firstOrFail()->getTranslation('review', 'ar'));
    }

    public function test_arabic_review_over_140_characters_is_rejected_with_a_clear_message(): void
    {
        $this->create()
            ->fillForm($this->validData(['review.ar' => str_repeat('ب', 141)]))
            ->call('create')
            ->assertHasFormErrors(['review.ar' => 'max'])
            ->assertSee(__('admin.cms.field_review_ar_max_error'));

        $this->assertDatabaseCount('testimonials', 0);
    }

    public function test_arabic_review_containing_english_letters_is_rejected_with_a_clear_message(): void
    {
        $this->create()
            ->fillForm($this->validData(['review.ar' => 'تجربة رائعة مع Example Site وكان التعامل ممتازاً.']))
            ->call('create')
            ->assertHasFormErrors(['review.ar' => 'regex'])
            ->assertSee(__('admin.cms.field_review_ar_charset_error'));
    }

    public function test_arabic_review_with_letters_digits_spaces_and_punctuation_is_accepted(): void
    {
        $review = 'تجربة رائعة مع الشركة، كان التعامل احترافياً (١٠/١٠) وتم تنفيذ المشروع في 2026 بشكل ممتاز!';

        $this->create()
            ->fillForm($this->validData(['review.ar' => $review]))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame($review, Testimonial::query()->firstOrFail()->getTranslation('review', 'ar'));
    }

    // ── Required / optional status is unchanged ────────────────────────────

    public function test_english_review_is_still_required(): void
    {
        $this->create()
            ->fillForm($this->validData(['review.en' => null]))
            ->call('create')
            ->assertHasFormErrors(['review.en' => 'required']);
    }

    public function test_arabic_review_is_still_optional(): void
    {
        $this->create()
            ->fillForm($this->validData(['review.ar' => null]))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseCount('testimonials', 1);
    }

    // ── Edit page shares the same schema ───────────────────────────────────

    public function test_edit_page_applies_the_same_review_validation(): void
    {
        $testimonial = Testimonial::factory()->create([
            'review' => ['en' => self::VALID_EN, 'ar' => self::VALID_AR],
        ]);

        $this->edit($testimonial)
            ->fillForm([
                'review.en' => str_repeat('a', 141),
                'review.ar' => 'الخدمة Great وتم تنفيذ المشروع بشكل ممتاز.',
            ])
            ->call('save')
            ->assertHasFormErrors(['review.en' => 'max', 'review.ar' => 'regex']);

        $this->assertSame(self::VALID_EN, $testimonial->fresh()->getTranslation('review', 'en'));
    }

    public function test_edit_page_saves_valid_reviews(): void
    {
        $testimonial = Testimonial::factory()->create([
            'review' => ['en' => self::VALID_EN, 'ar' => self::VALID_AR],
        ]);

        $this->edit($testimonial)
            ->fillForm([
                'review.en' => 'Great experience working with Example Site. Very professional throughout.',
                'review.ar' => 'تجربة رائعة مع الشركة.',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Great experience working with Example Site. Very professional throughout.', $testimonial->fresh()->getTranslation('review', 'en'));
        $this->assertSame('تجربة رائعة مع الشركة.', $testimonial->fresh()->getTranslation('review', 'ar'));
    }
}
