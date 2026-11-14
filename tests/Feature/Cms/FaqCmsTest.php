<?php

namespace Tests\Feature\Cms;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContentStatus;
use App\Filament\Pages\WebsiteContentSectionsPage;
use App\Filament\Resources\FaqCategoryResource\Pages\EditFaqCategory;
use App\Filament\Resources\FaqResource\Pages\CreateFaq;
use App\Filament\Resources\FaqResource\Pages\EditFaq;
use App\Filament\Resources\PageSectionResource\Pages\EditPageSection;
use App\Models\Admin;
use App\Models\Faq;
use App\Models\FaqCategory;
use App\Models\Page;
use App\Models\PageSection;
use Database\Seeders\FaqSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The FAQ page the frontend (vtravel-design/pages/faq.vue) renders: its own
 * words under Website Content → FAQ Page, and the published catalogue under
 * FAQs and FAQ Categories.
 *
 * The catalogue is the dashboard's existing modules, so there is no second
 * copy of a question anywhere. What is new is that a question may be filed
 * under several categories — which is what the page's filter chips match
 * on — and that both modules are written in the five public content
 * languages.
 */
class FaqCmsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(RolesPermissionsSeeder::class);
        $this->seed(FaqSeeder::class);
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

    private function section(string $sectionKey): PageSection
    {
        $page = Page::query()->where('key', 'faq')->firstOrFail();

        return PageSection::query()->where('page_id', $page->id)->where('section_key', $sectionKey)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function apiSection(string $sectionKey, string $locale = 'en'): array
    {
        return collect($this->getJson('/api/public/pages/faq/sections?lang='.$locale)->assertOk()->json('data.sections'))
            ->firstWhere('section_key', $sectionKey);
    }

    /** @return list<array<string, mixed>> */
    private function apiQuestions(string $locale = 'en', ?string $category = null): array
    {
        $url = '/api/public/faqs?lang='.$locale.($category === null ? '' : '&category='.$category);

        return $this->getJson($url)->assertOk()->json('data');
    }

    // ── The page's own words ───────────────────────────────────────────────

    public function test_the_page_has_only_the_two_blocks_whose_words_it_owns(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentSectionsPage::class, ['pageKey' => 'faq'])
            ->assertOk();

        $this->assertSame(['hero', 'help'], $component->instance()->getSections()->pluck('section_key')->all());
    }

    public function test_the_page_says_where_the_questions_themselves_are_edited(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, [
                'record' => $this->section('hero')->getRouteKey(),
            ])
            ->assertOk()
            ->assertSee(__('admin.cms.faq_page_helper'));
    }

    public function test_the_page_copy_is_served_in_each_content_language(): void
    {
        $expected = [
            'en' => 'Frequently Asked Questions',
            'fr' => 'Questions fréquentes',
            'zh' => '常见问题',
        ];

        foreach ($expected as $locale => $title) {
            $this->assertSame($title, $this->apiSection('hero', $locale)['title']);
        }

        $this->assertSame('还有疑问吗？', $this->apiSection('help', 'zh')['title']);
        $this->assertSame('通过 WhatsApp 联系我们', $this->apiSection('help', 'zh')['data']['cta_text']);
    }

    // ── The catalogue ──────────────────────────────────────────────────────

    public function test_seeding_writes_the_catalogue_the_frontend_renders(): void
    {
        $categories = FaqCategory::query()->where('status', ContentStatus::Published)->orderBy('sort_order')->get();

        $this->assertSame(
            ['booking', 'payments', 'journeys', 'transfers', 'before', 'during', 'changes', 'other'],
            $categories->pluck('slug')->all(),
        );
        $this->assertSame(['calendar', 'card', 'map', 'car', 'suitcase', 'camera', 'refresh', 'dots'], $categories->pluck('icon')->all());

        $questions = Faq::query()->where('status', ContentStatus::Published)->orderBy('sort_order')->get();

        $this->assertCount(9, $questions);

        foreach (['en', 'fr', 'de', 'ru', 'zh'] as $locale) {
            $this->assertNotEmpty($questions->first()->getTranslation('question', $locale, false));
            $this->assertNotEmpty($questions->first()->getTranslation('answer', $locale, false));
        }
    }

    public function test_a_question_can_be_filed_under_several_categories(): void
    {
        $included = Faq::query()->where('slug', 'included')->firstOrFail();

        $this->assertSame(['journeys', 'during'], $included->categories->pluck('slug')->all());
    }

    public function test_the_starter_kits_own_catalogue_is_taken_out_of_publication(): void
    {
        // What an existing database still holds: the starter's placeholder
        // categories and the questions that only belong to them.
        $starter = FaqCategory::factory()->create(['slug' => 'general', 'status' => ContentStatus::Published]);
        $question = Faq::factory()->create(['status' => ContentStatus::Published]);
        $question->categories()->attach($starter->id);

        $kept = Faq::factory()->create(['status' => ContentStatus::Published]);
        $kept->categories()->attach([$starter->id, FaqCategory::query()->where('slug', 'booking')->value('id')]);

        $this->seed(FaqSeeder::class);

        $this->assertSame(ContentStatus::Archived, $starter->fresh()->status);
        $this->assertSame(ContentStatus::Archived, $question->fresh()->status);
        // A question an administrator has since filed under one of this
        // project's categories stays published, where they put it.
        $this->assertSame(ContentStatus::Published, $kept->fresh()->status);
    }

    public function test_reseeding_keeps_admin_edits(): void
    {
        $question = Faq::query()->where('slug', 'how-pay')->firstOrFail();
        $question->setTranslation('question', 'en', 'When do I pay?');
        $question->sort_order = 9;
        $question->save();
        $question->categories()->sync([FaqCategory::query()->where('slug', 'other')->value('id')]);

        $this->seed(FaqSeeder::class);

        $question = $question->fresh();
        $this->assertSame('When do I pay?', $question->getTranslation('question', 'en'));
        $this->assertSame(9, $question->sort_order);
        // Which chips a question belongs under is an editorial decision.
        $this->assertSame(['other'], $question->categories->pluck('slug')->all());
        $this->assertCount(9, Faq::query()->whereNotNull('slug')->get());
    }

    // ── Editing ────────────────────────────────────────────────────────────

    public function test_a_question_is_written_one_language_at_a_time(): void
    {
        $question = Faq::query()->where('slug', 'deposit')->firstOrFail();

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditFaq::class, ['record' => $question->getRouteKey()])
            ->assertOk();

        foreach (['en', 'fr', 'de', 'ru', 'zh', 'uk'] as $locale) {
            $tab = "faq_locales_{$locale}";

            $component->assertFormFieldExists("{$tab}.question.{$locale}")
                ->assertFormFieldExists("{$tab}.answer.{$locale}");
        }

        // Shared settings: stored once, outside the language tabs.
        $component->assertFormFieldExists('categories')
            ->assertFormFieldExists('status')
            ->assertFormFieldExists('sort_order')
            ->assertFormFieldDoesNotExist('faq_locales_ar.question.ar');

        $component->fillForm(['question.zh' => '需要押金吗？'])
            ->call('save')
            ->assertHasNoFormErrors();

        $question->refresh();
        $this->assertSame('需要押金吗？', $question->getTranslation('question', 'zh'));
        $this->assertSame('Is there an online payment or deposit?', $question->getTranslation('question', 'en'));
    }

    public function test_a_category_is_written_one_language_at_a_time_and_keeps_its_icon_and_slug(): void
    {
        $category = FaqCategory::query()->where('slug', 'payments')->firstOrFail();

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditFaqCategory::class, ['record' => $category->getRouteKey()])
            ->assertOk();

        foreach (['en', 'fr', 'de', 'ru', 'zh', 'uk'] as $locale) {
            $component->assertFormFieldExists("faq_category_locales_{$locale}.name.{$locale}");
        }

        $component->assertFormFieldExists('slug')
            ->assertFormFieldDoesNotExist('icon')
            ->assertFormFieldExists('icon_image')
            ->assertFormFieldExists('icon_image_dark')
            ->assertFormFieldDoesNotExist('faq_category_locales_ar.name.ar');

        $iconMediaId = $category->getFirstMedia('icon_image')->id;

        $component->fillForm(['name.de' => 'Bezahlung'])
            ->call('save')
            ->assertHasNoFormErrors();

        $category->refresh();
        $this->assertSame('Bezahlung', $category->getTranslation('name', 'de'));
        $this->assertSame('card', $category->icon);
        $this->assertSame('payments', $category->slug);
        $this->assertSame($iconMediaId, $category->getFirstMedia('icon_image')->id);
    }

    public function test_a_category_can_use_custom_uploaded_artwork_in_both_themes(): void
    {
        $category = FaqCategory::query()->where('slug', 'payments')->firstOrFail();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditFaqCategory::class, ['record' => $category->getRouteKey()])
            ->fillForm([
                'icon_image' => UploadedFile::fake()->image('custom.png', 32, 32),
                'icon_image_dark' => UploadedFile::fake()->image('custom-dark.png', 32, 32),
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $category->refresh();

        $this->assertSame('custom', $category->getFirstMedia('icon_image')->name);
        $this->assertSame('custom-dark', $category->getFirstMedia('icon_image_dark')->name);
        $this->assertSame('card', $category->icon);
    }

    public function test_a_category_rejects_a_non_image_icon_without_replacing_its_artwork(): void
    {
        $category = FaqCategory::query()->where('slug', 'payments')->firstOrFail();
        $iconMediaId = $category->getFirstMedia('icon_image')->id;

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditFaqCategory::class, ['record' => $category->getRouteKey()])
            ->fillForm(['icon_image' => UploadedFile::fake()->create('document.pdf', 10, 'application/pdf')])
            ->call('save')
            ->assertHasFormErrors(['icon_image']);

        $this->assertSame($iconMediaId, $category->fresh()->getFirstMedia('icon_image')->id);
    }

    public function test_a_new_question_can_be_filed_under_several_categories_at_once(): void
    {
        $journeys = FaqCategory::query()->where('slug', 'journeys')->firstOrFail();
        $during = FaqCategory::query()->where('slug', 'during')->firstOrFail();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(CreateFaq::class)
            ->fillForm([
                'question.en' => 'Can I bring my children?',
                'answer.en' => 'Yes. Tell us their ages in your request.',
                'categories' => [$journeys->id, $during->id],
                'status' => ContentStatus::Published->value,
                'sort_order' => 10,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $created = Faq::query()->whereNull('slug')->sole();

        $this->assertSame(['journeys', 'during'], $created->categories->pluck('slug')->all());
    }

    // ── What the page is served ────────────────────────────────────────────

    public function test_the_questions_are_served_in_order_with_every_category_they_belong_to(): void
    {
        $questions = $this->apiQuestions('zh');

        $this->assertCount(9, $questions);
        $this->assertSame('book-private-journey', $questions[0]['slug']);
        $this->assertSame('我该如何预订私人旅程？', $questions[0]['question']);
        $this->assertSame(['booking'], $questions[0]['categories']);
        $this->assertSame(['journeys', 'during'], $questions[5]['categories']);
    }

    public function test_filtering_by_a_category_returns_every_question_filed_under_it(): void
    {
        $this->assertSame(
            ['customize', 'included'],
            array_column($this->apiQuestions('en', 'journeys'), 'slug'),
        );

        // The same question answers another chip too, and is listed under it.
        $this->assertSame(['included'], array_column($this->apiQuestions('en', 'during'), 'slug'));
    }

    public function test_an_unpublished_question_disappears_from_its_category(): void
    {
        Faq::query()->where('slug', 'how-pay')->update(['status' => ContentStatus::Draft]);

        $this->assertSame(
            ['deposit'],
            array_column($this->apiQuestions('en', 'payments'), 'slug'),
            'The draft question is gone; the published one stays.',
        );
    }

    public function test_an_unpublished_category_stops_being_a_chip_and_stops_matching(): void
    {
        FaqCategory::query()->where('slug', 'payments')->update(['status' => ContentStatus::Archived]);

        $categories = collect($this->getJson('/api/public/faq-categories')->assertOk()->json('data'))->pluck('slug');

        $this->assertFalse($categories->contains('payments'));

        // A chip the page cannot show must not be a filter that still works.
        $this->assertSame([], $this->apiQuestions('en', 'payments'));

        // The questions themselves stay published — they simply no longer
        // claim a category the page has withdrawn.
        $deposit = collect($this->apiQuestions('en'))->firstWhere('slug', 'deposit');
        $this->assertNotNull($deposit);
        $this->assertSame([], $deposit['categories']);
    }

    public function test_a_missing_translation_falls_back_to_english(): void
    {
        $question = Faq::query()->where('slug', 'insurance')->firstOrFail();
        $question->forgetTranslation('question', 'ru');
        $question->save();

        $served = collect($this->apiQuestions('ru'))->firstWhere('slug', 'insurance');

        $this->assertSame('Is travel insurance included?', $served['question']);
    }

    public function test_the_page_carries_seo_metadata_and_the_frontends_own_path(): void
    {
        $page = Page::query()->where('key', 'faq')->firstOrFail();

        $this->assertSame('Frequently Asked Questions | TheVTravel', $page->getTranslation('meta_title', 'en'));
        $this->assertSame('常见问题 | TheVTravel', $page->getTranslation('meta_title', 'zh'));
        $this->assertSame('/faq', $page->getTranslation('public_path', 'en'));
    }
}
