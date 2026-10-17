<?php

namespace Tests\Feature\Admin;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Filament\Resources\JobPostingResource\Pages\EditJobPosting;
use App\Models\Admin;
use App\Models\JobPosting;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The optional SEO overrides on the Job Posting form: saved per locale when
 * typed, and left null — so the public fallbacks keep working — when blank.
 */
class JobPostingSeoFormTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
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

    public function test_edit_form_loads_existing_seo_overrides(): void
    {
        $job = JobPosting::factory()->create([
            'meta_title' => ['en' => 'Backend | Example Site', 'ar' => 'باك إند | Example Site'],
            'meta_description' => ['en' => 'Apply now.', 'ar' => 'قدّم الآن.'],
        ]);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditJobPosting::class, ['record' => $job->getRouteKey()])
            ->assertOk()
            ->assertFormSet([
                'meta_title.en' => 'Backend | Example Site',
                'meta_title.ar' => 'باك إند | Example Site',
                'meta_description.en' => 'Apply now.',
                'meta_description.ar' => 'قدّم الآن.',
            ]);
    }

    public function test_seo_overrides_are_optional_and_saved_per_locale(): void
    {
        $job = JobPosting::factory()->create([
            'title' => ['en' => 'Hiring Backend Developer', 'ar' => 'مطلوب مطور'],
        ]);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditJobPosting::class, ['record' => $job->getRouteKey()])
            ->fillForm([
                'meta_title.en' => 'Backend Developer Job | Example Site',
                'meta_description.en' => 'Join our engineering team.',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $job->refresh();

        $this->assertSame('Backend Developer Job | Example Site', $job->getTranslation('meta_title', 'en'));
        $this->assertSame('Join our engineering team.', $job->getTranslation('meta_description', 'en'));
        $this->assertSame('Backend Developer Job | Example Site', $job->resolvedMetaTitle('en'));
        // The Arabic override was left blank, so the Arabic title still wins.
        $this->assertSame('مطلوب مطور', $job->resolvedMetaTitle('ar'));

        $this->getJson("/api/jobs/{$job->slug}")->assertOk()
            ->assertJsonPath('data.job.meta_title', 'Backend Developer Job | Example Site')
            ->assertJsonPath('data.job.meta_description', 'Join our engineering team.');
    }

    public function test_saving_without_touching_seo_keeps_fallbacks_working(): void
    {
        $job = JobPosting::factory()->create([
            'title' => ['en' => 'Hiring QA Engineer', 'ar' => 'مطلوب مهندس جودة'],
            'description' => ['en' => 'Test everything.', 'ar' => 'اختبر كل شيء.'],
        ]);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditJobPosting::class, ['record' => $job->getRouteKey()])
            ->fillForm(['sort_order' => 5])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->getJson("/api/jobs/{$job->slug}")->assertOk()
            ->assertJsonPath('data.job.meta_title', 'Hiring QA Engineer')
            ->assertJsonPath('data.job.meta_description', 'Test everything.');
    }
}
