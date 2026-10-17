<?php

namespace Tests\Feature\Cms;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Filament\Resources\TestimonialResource\Pages\ListTestimonials;
use App\Models\Admin;
use App\Models\Testimonial;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Testimonials → list: the avatar thumbnail must render the already stored
 * media. The avatar collection lives on a disk that publishes a
 * host-relative URL (/storage/...), which a plain ImageColumn fed that URL
 * as its state would misread as a path on Filament's default disk and drop,
 * emitting an empty <img src>.
 */
class TestimonialAvatarColumnTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_the_table_renders_the_stored_avatar_url_as_is(): void
    {
        $testimonial = Testimonial::factory()->create();
        $testimonial->addMedia(UploadedFile::fake()->image('avatar.png'))->toMediaCollection('avatar');

        $avatarUrl = $testimonial->getFirstMediaUrl('avatar');

        $this->assertStringStartsWith('/storage/', $avatarUrl);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(ListTestimonials::class)
            ->assertOk()
            ->loadTable()
            ->assertSeeHtml('src="'.$avatarUrl.'"');
    }

    public function test_a_testimonial_without_an_avatar_renders_no_broken_thumbnail(): void
    {
        Testimonial::factory()->create(['author_name' => 'Avatarless Client']);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(ListTestimonials::class)
            ->assertOk()
            ->loadTable()
            ->assertSee('Avatarless Client')
            ->assertDontSeeHtml('src=""');
    }
}
