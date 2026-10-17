<?php

namespace Tests\Feature\Landing;

use App\Enums\ContentStatus;
use App\Models\TeamMember;
use Database\Seeders\TeamMembersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

class TeamMemberTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
    }

    public function test_photo_collection_lives_on_the_public_filament_disk(): void
    {
        $member = TeamMember::factory()->create();
        $media = $member->addMedia(UploadedFile::fake()->image('me.png'))->toMediaCollection('photo');

        $this->assertSame('filament_public', $media->disk);
    }

    public function test_factory_creates_valid_team_member(): void
    {
        $member = TeamMember::factory()->create();

        $this->assertDatabaseHas('team_members', ['id' => $member->id]);
        $this->assertNotEmpty($member->getTranslation('role', 'en'));
    }

    public function test_role_is_translatable(): void
    {
        $member = TeamMember::factory()->create([
            'role' => ['en' => 'CEO', 'ar' => 'الرئيس التنفيذي'],
        ]);

        $this->assertSame('CEO', $member->fresh()->getTranslation('role', 'en'));
        $this->assertSame('الرئيس التنفيذي', $member->fresh()->getTranslation('role', 'ar'));
    }

    public function test_display_name_follows_the_app_locale_and_falls_back_to_english(): void
    {
        $member = TeamMember::factory()->create([
            'name' => ['en' => 'Eng. Amr', 'ar' => 'م. عمرو'],
        ]);
        $englishOnly = TeamMember::factory()->create([
            'name' => ['en' => 'Sayed', 'ar' => null],
        ]);

        $this->assertEqualsCanonicalizing(['en' => 'Eng. Amr', 'ar' => 'م. عمرو'], $member->getTranslations('name'));

        app()->setLocale('en');
        $this->assertSame('Eng. Amr', $member->display_name);
        $this->assertSame('Sayed', $englishOnly->display_name);

        app()->setLocale('ar');
        $this->assertSame('م. عمرو', $member->display_name);
        $this->assertSame('Sayed', $englishOnly->display_name);
    }

    public function test_status_is_cast_to_enum(): void
    {
        $member = TeamMember::factory()->create(['status' => ContentStatus::Draft]);

        $this->assertInstanceOf(ContentStatus::class, $member->fresh()->status);
        $this->assertSame(ContentStatus::Draft, $member->fresh()->status);
    }

    public function test_published_scope_excludes_draft(): void
    {
        TeamMember::factory()->create(['status' => ContentStatus::Published]);
        TeamMember::factory()->draft()->create();

        $this->assertSame(1, TeamMember::published()->count());
    }

    public function test_ordered_scope_sorts_by_sort_order(): void
    {
        TeamMember::factory()->create(['name' => 'Second', 'sort_order' => 2]);
        TeamMember::factory()->create(['name' => 'First', 'sort_order' => 1]);

        $members = TeamMember::ordered()->get();

        $this->assertSame('First', $members->first()->name);
        $this->assertSame('Second', $members->last()->name);
    }

    public function test_soft_deletes_are_supported(): void
    {
        $member = TeamMember::factory()->create();

        $member->delete();

        $this->assertSoftDeleted('team_members', ['id' => $member->id]);
    }

    public function test_seeder_creates_the_designed_team_members(): void
    {
        $this->seed(TeamMembersSeeder::class);

        $this->assertSame('Eng. Amr', TeamMember::query()->where('name->en', 'Eng. Amr')->firstOrFail()->getTranslation('name', 'en'));
        $this->assertSame('Sayed', TeamMember::query()->where('name->en', 'Sayed')->firstOrFail()->getTranslation('name', 'en'));
        $this->assertSame('Ahmed Hosam', TeamMember::query()->where('name->en', 'Ahmed Hosam')->firstOrFail()->getTranslation('name', 'en'));
        $this->assertSame('Mahmoud Ali', TeamMember::query()->where('name->en', 'Mahmoud Ali')->firstOrFail()->getTranslation('name', 'en'));
    }

    public function test_seeder_is_idempotent(): void
    {
        $this->seed(TeamMembersSeeder::class);
        $countBefore = TeamMember::count();
        $mediaBefore = Media::count();

        $this->seed(TeamMembersSeeder::class);

        $this->assertSame($countBefore, TeamMember::count());
        $this->assertSame($mediaBefore, Media::count());
    }

    public function test_seeder_attaches_a_placeholder_photo_only_while_the_member_has_none(): void
    {
        $this->seed(TeamMembersSeeder::class);

        $sayed = TeamMember::query()->where('name->en', 'Sayed')->firstOrFail();
        $this->assertSame('team-sayed-placeholder.svg', $sayed->getFirstMedia('photo')->file_name);
        $this->assertSame('filament_public', $sayed->getFirstMedia('photo')->disk);

        $sayed->clearMediaCollection('photo');
        $upload = $sayed->addMedia(UploadedFile::fake()->image('sayed.png'))->toMediaCollection('photo');

        $this->seed(TeamMembersSeeder::class);

        $this->assertSame($upload->id, $sayed->fresh()->getFirstMedia('photo')->id);
        $this->assertCount(1, $sayed->fresh()->getMedia('photo'));
    }
}
