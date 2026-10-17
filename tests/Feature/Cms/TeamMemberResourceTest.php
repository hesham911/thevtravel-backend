<?php

namespace Tests\Feature\Cms;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContentStatus;
use App\Filament\Resources\TeamMemberResource\Pages\CreateTeamMember;
use App\Filament\Resources\TeamMemberResource\Pages\EditTeamMember;
use App\Filament\Resources\TeamMemberResource\Pages\ListTeamMembers;
use App\Models\Admin;
use App\Models\TeamMember;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A team member's name is bilingual like their role: two inputs in the
 * dashboard, one {"en","ar"} JSON column, and a single localized string on
 * the public API.
 */
class TeamMemberResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesPermissionsSeeder::class);

        Storage::fake('public');
        Storage::fake('filament_public');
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

    public function test_team_member_can_be_created_with_english_and_arabic_names(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(CreateTeamMember::class)
            ->fillForm([
                'name.en' => 'Eng. Amr',
                'name.ar' => 'م. عمرو',
                'role.en' => 'CEO',
                'role.ar' => 'الرئيس التنفيذي',
                'status' => ContentStatus::Published->value,
                'sort_order' => 1,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $member = TeamMember::query()->where('name->en', 'Eng. Amr')->firstOrFail();

        $this->assertEqualsCanonicalizing(['en' => 'Eng. Amr', 'ar' => 'م. عمرو'], $member->getTranslations('name'));
        $this->assertSame('CEO', $member->getTranslation('role', 'en'));
    }

    public function test_arabic_name_is_optional_and_english_is_required(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(CreateTeamMember::class)
            ->fillForm([
                'name.en' => null,
                'name.ar' => 'م. عمرو',
                'role.en' => 'CEO',
                'status' => ContentStatus::Published->value,
            ])
            ->call('create')
            ->assertHasFormErrors(['name.en' => 'required']);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(CreateTeamMember::class)
            ->fillForm([
                'name.en' => 'Sayed',
                'name.ar' => null,
                'role.en' => 'Frontend Developer',
                'status' => ContentStatus::Published->value,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $member = TeamMember::query()->where('name->en', 'Sayed')->firstOrFail();

        $this->assertSame('Sayed', $member->getTranslation('name', 'en'));
        $this->assertSame('Sayed', $member->getTranslation('name', 'ar'), 'Arabic falls back to English.');
    }

    public function test_edit_form_prefills_both_names_and_updates_them(): void
    {
        $member = TeamMember::factory()->create([
            'name' => ['en' => 'Ahmed Hosam', 'ar' => 'أحمد حسام'],
        ]);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditTeamMember::class, ['record' => $member->getRouteKey()])
            ->assertFormSet([
                'name.en' => 'Ahmed Hosam',
                'name.ar' => 'أحمد حسام',
            ])
            ->fillForm([
                'name.en' => 'Ahmed H.',
                'name.ar' => 'أحمد ح.',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertEqualsCanonicalizing(['en' => 'Ahmed H.', 'ar' => 'أحمد ح.'], $member->fresh()->getTranslations('name'));
    }

    public function test_list_shows_the_english_name_and_searches_both_languages(): void
    {
        $amr = TeamMember::factory()->create(['name' => ['en' => 'Eng. Amr', 'ar' => 'م. عمرو']]);
        $sayed = TeamMember::factory()->create(['name' => ['en' => 'Sayed', 'ar' => 'سيد']]);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(ListTeamMembers::class)
            ->assertCanSeeTableRecords([$amr, $sayed])
            ->assertTableColumnStateSet('name', 'Eng. Amr', $amr)
            ->searchTable('سيد')
            ->assertCanSeeTableRecords([$sayed])
            ->assertCanNotSeeTableRecords([$amr]);
    }

    public function test_public_about_us_returns_the_name_for_the_request_locale_with_english_fallback(): void
    {
        TeamMember::factory()->create(['name' => ['en' => 'Eng. Amr', 'ar' => 'م. عمرو'], 'sort_order' => 1]);
        TeamMember::factory()->create(['name' => ['en' => 'Sayed', 'ar' => null], 'sort_order' => 2]);

        $this->getJson('/api/about-us?lang=en')
            ->assertOk()
            ->assertJsonPath('data.team.0.name', 'Eng. Amr')
            ->assertJsonPath('data.team.1.name', 'Sayed');

        $this->getJson('/api/about-us?lang=ar')
            ->assertOk()
            ->assertJsonPath('data.team.0.name', 'م. عمرو')
            ->assertJsonPath('data.team.1.name', 'Sayed');
    }
}
