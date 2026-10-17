<?php

namespace Tests\Feature\Auth\Admin;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Filament\Resources\BlogResource;
use App\Filament\Resources\BlogResource\Pages\ListBlogs;
use App\Filament\Resources\ContactMessageResource;
use App\Filament\Resources\ContactMessageResource\Pages\ListContactMessages;
use App\Models\Admin;
use App\Models\Blog;
use App\Models\ContactMessage;
use Database\Seeders\RolesPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Bulk actions used to be the hole in the policies.
 *
 * Filament resolves DeleteBulkAction / ForceDeleteBulkAction /
 * RestoreBulkAction against the `deleteAny` / `forceDeleteAny` / `restoreAny`
 * policy methods, and those were missing. With strict authorization off,
 * Filament treats a missing ability as ALLOW, so any admin who could merely
 * *see* a list could select every row and delete — or permanently force-delete
 * — all of it. These tests pin the ability methods that closed that.
 */
class ResourceBulkActionPermissionsTest extends TestCase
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

    // ─── Content resources ───────────────────────────────────────────────────

    public function test_content_view_alone_cannot_bulk_delete(): void
    {
        $this->actingWith(['content.view']);

        $this->assertFalse(BlogResource::canDeleteAny());
    }

    public function test_content_delete_allows_bulk_delete(): void
    {
        $this->actingWith(['content.view', 'content.delete']);

        $this->assertTrue(BlogResource::canDeleteAny());
    }

    public function test_content_view_alone_cannot_bulk_force_delete_or_restore(): void
    {
        $this->actingWith(['content.view']);

        $this->assertFalse(BlogResource::canForceDeleteAny());
        $this->assertFalse(BlogResource::canRestoreAny());
    }

    public function test_the_dedicated_permissions_allow_bulk_force_delete_and_restore(): void
    {
        $this->actingWith(['content.view', 'content.delete', 'content.update']);

        $this->assertTrue(BlogResource::canForceDeleteAny());
        $this->assertTrue(BlogResource::canRestoreAny());
    }

    public function test_the_bulk_delete_action_is_hidden_without_content_delete(): void
    {
        Blog::factory()->count(2)->create();
        $this->actingWith(['content.view']);

        Livewire::test(ListBlogs::class)
            ->assertTableBulkActionHidden('delete');
    }

    public function test_the_bulk_delete_action_is_visible_with_content_delete(): void
    {
        Blog::factory()->count(2)->create();
        $this->actingWith(['content.view', 'content.delete']);

        Livewire::test(ListBlogs::class)
            ->assertTableBulkActionVisible('delete');
    }

    public function test_a_crafted_bulk_delete_without_content_delete_leaves_the_rows_alone(): void
    {
        $blogs = Blog::factory()->count(2)->create();
        $this->actingWith(['content.view']);

        Livewire::test(ListBlogs::class)
            ->call('mountAction', 'delete', [], ['table' => true, 'bulk' => true])
            ->call('callMountedAction');

        foreach ($blogs as $blog) {
            $this->assertNotSoftDeleted($blog);
        }
    }

    // ─── Contact messages ────────────────────────────────────────────────────

    public function test_contact_messages_view_alone_cannot_bulk_delete(): void
    {
        $this->actingWith(['contact_messages.view']);

        $this->assertFalse(ContactMessageResource::canDeleteAny());
        $this->assertFalse(ContactMessageResource::canForceDeleteAny());
        $this->assertFalse(ContactMessageResource::canRestoreAny());
    }

    public function test_contact_messages_delete_allows_the_bulk_abilities(): void
    {
        $this->actingWith(['contact_messages.view', 'contact_messages.delete']);

        $this->assertTrue(ContactMessageResource::canDeleteAny());
        $this->assertTrue(ContactMessageResource::canForceDeleteAny());
        $this->assertTrue(ContactMessageResource::canRestoreAny());
    }

    public function test_a_crafted_contact_message_bulk_delete_is_refused(): void
    {
        $messages = ContactMessage::factory()->count(2)->create();
        $this->actingWith(['contact_messages.view']);

        Livewire::test(ListContactMessages::class)
            ->call('mountAction', 'delete', [], ['table' => true, 'bulk' => true])
            ->call('callMountedAction');

        foreach ($messages as $message) {
            $this->assertNotSoftDeleted($message);
        }
    }

    // ─── Strict authorization ────────────────────────────────────────────────

    public function test_the_panel_runs_with_strict_authorization(): void
    {
        $this->assertTrue(
            Filament::getPanel('admin')->isAuthorizationStrict(),
            'Strict authorization must stay on: without it a missing policy method silently allows the action.',
        );
    }
}
