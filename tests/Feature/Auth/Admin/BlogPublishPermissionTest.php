<?php

namespace Tests\Feature\Auth\Admin;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContentStatus;
use App\Filament\Resources\BlogResource\Pages\CreateBlog;
use App\Filament\Resources\BlogResource\Pages\EditBlog;
use App\Models\Admin;
use App\Models\Blog;
use Database\Seeders\RolesPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * content.publish exists in the permission table but used to be enforced
 * nowhere: the publish/archive actions only checked the record's current status,
 * and the status field on the form was writable by anyone with content.update.
 *
 * The rule now: content.update lets an admin rewrite a post; moving it between
 * draft, published and archived takes content.publish.
 */
class BlogPublishPermissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function actingWith(array $permissions): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::Admin,
            'password' => Hash::make('password'),
        ]);
        $admin->givePermissionTo($permissions);

        $this->actingAs($admin, 'admin');

        return $admin;
    }

    private function draft(): Blog
    {
        return Blog::factory()->create([
            'status' => ContentStatus::Draft,
            'published_at' => null,
        ]);
    }

    private function published(): Blog
    {
        return Blog::factory()->create([
            'status' => ContentStatus::Published,
            'published_at' => now(),
        ]);
    }

    // ─── The publish action ──────────────────────────────────────────────────

    public function test_the_publish_action_is_hidden_without_content_publish(): void
    {
        $blog = $this->draft();
        $this->actingWith(['content.view', 'content.update']);

        Livewire::test(EditBlog::class, ['record' => $blog->getKey()])
            ->assertActionHidden('publish');
    }

    public function test_the_publish_action_is_visible_with_content_publish(): void
    {
        $blog = $this->draft();
        $this->actingWith(['content.view', 'content.update', 'content.publish']);

        Livewire::test(EditBlog::class, ['record' => $blog->getKey()])
            ->assertActionVisible('publish');
    }

    public function test_a_crafted_publish_call_leaves_the_post_a_draft(): void
    {
        $blog = $this->draft();
        $this->actingWith(['content.view', 'content.update']);

        Livewire::test(EditBlog::class, ['record' => $blog->getKey()])
            ->call('mountAction', 'publish')
            ->call('callMountedAction');

        $this->assertSame(ContentStatus::Draft, $blog->fresh()->status);
        $this->assertNull($blog->fresh()->published_at);
    }

    public function test_content_publish_can_actually_publish(): void
    {
        $blog = $this->draft();
        $this->actingWith(['content.view', 'content.update', 'content.publish']);

        Livewire::test(EditBlog::class, ['record' => $blog->getKey()])
            ->callAction('publish');

        $this->assertSame(ContentStatus::Published, $blog->fresh()->status);
        $this->assertNotNull($blog->fresh()->published_at);
    }

    // ─── The archive action ──────────────────────────────────────────────────

    public function test_the_archive_action_is_hidden_without_content_publish(): void
    {
        $blog = $this->published();
        $this->actingWith(['content.view', 'content.update']);

        Livewire::test(EditBlog::class, ['record' => $blog->getKey()])
            ->assertActionHidden('archive');
    }

    public function test_a_crafted_archive_call_leaves_the_post_published(): void
    {
        $blog = $this->published();
        $this->actingWith(['content.view', 'content.update']);

        Livewire::test(EditBlog::class, ['record' => $blog->getKey()])
            ->call('mountAction', 'archive')
            ->call('callMountedAction');

        $this->assertSame(ContentStatus::Published, $blog->fresh()->status);
    }

    public function test_content_publish_can_actually_archive(): void
    {
        $blog = $this->published();
        $this->actingWith(['content.view', 'content.update', 'content.publish']);

        Livewire::test(EditBlog::class, ['record' => $blog->getKey()])
            ->callAction('archive');

        $this->assertSame(ContentStatus::Archived, $blog->fresh()->status);
    }

    // ─── The form bypass ─────────────────────────────────────────────────────

    public function test_the_status_field_is_disabled_without_content_publish(): void
    {
        $blog = $this->draft();
        $this->actingWith(['content.view', 'content.update']);

        Livewire::test(EditBlog::class, ['record' => $blog->getKey()])
            ->assertFormFieldDisabled('status')
            ->assertFormFieldDisabled('published_at');
    }

    public function test_the_status_field_is_enabled_with_content_publish(): void
    {
        $blog = $this->draft();
        $this->actingWith(['content.view', 'content.update', 'content.publish']);

        Livewire::test(EditBlog::class, ['record' => $blog->getKey()])
            ->assertFormFieldEnabled('status')
            ->assertFormFieldEnabled('published_at');
    }

    public function test_the_form_cannot_publish_a_post_without_content_publish(): void
    {
        $blog = $this->draft();
        $this->actingWith(['content.view', 'content.update']);

        Livewire::test(EditBlog::class, ['record' => $blog->getKey()])
            ->fillForm([
                'status' => ContentStatus::Published->value,
                'published_at' => now()->toDateTimeString(),
            ])
            ->call('save');

        $this->assertSame(ContentStatus::Draft, $blog->fresh()->status);
        $this->assertNull($blog->fresh()->published_at);
    }

    public function test_the_form_cannot_unpublish_a_post_without_content_publish(): void
    {
        $blog = $this->published();
        $this->actingWith(['content.view', 'content.update']);

        Livewire::test(EditBlog::class, ['record' => $blog->getKey()])
            ->fillForm(['status' => ContentStatus::Draft->value])
            ->call('save');

        $this->assertSame(ContentStatus::Published, $blog->fresh()->status);
    }

    public function test_an_editor_can_still_change_the_content_itself(): void
    {
        $blog = $this->draft();
        $this->actingWith(['content.view', 'content.update']);

        Livewire::test(EditBlog::class, ['record' => $blog->getKey()])
            ->fillForm(['title.en' => 'Rewritten headline'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Rewritten headline', $blog->fresh()->getTranslation('title', 'en'));
        $this->assertSame(ContentStatus::Draft, $blog->fresh()->status);
    }

    public function test_a_new_post_is_forced_to_draft_without_content_publish(): void
    {
        $this->actingWith(['content.view', 'content.create', 'content.update']);

        Livewire::test(CreateBlog::class)
            ->fillForm([
                'title.en' => 'Sneaky launch',
                'slug' => 'sneaky-launch',
                'status' => ContentStatus::Published->value,
                'published_at' => now()->toDateTimeString(),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $blog = Blog::query()->where('slug', 'sneaky-launch')->firstOrFail();

        $this->assertSame(ContentStatus::Draft, $blog->status);
        $this->assertNull($blog->published_at);
    }

    public function test_a_new_post_can_be_published_with_content_publish(): void
    {
        $this->actingWith(['content.view', 'content.create', 'content.update', 'content.publish']);

        Livewire::test(CreateBlog::class)
            ->fillForm([
                'title.en' => 'Proper launch',
                'slug' => 'proper-launch',
                'status' => ContentStatus::Published->value,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(
            ContentStatus::Published,
            Blog::query()->where('slug', 'proper-launch')->firstOrFail()->status,
        );
    }
}
