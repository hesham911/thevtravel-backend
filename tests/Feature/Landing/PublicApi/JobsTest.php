<?php

namespace Tests\Feature\Landing\PublicApi;

use App\Enums\WorkType;
use App\Models\JobApplication;
use App\Models\JobPosting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class JobsTest extends TestCase
{
    use RefreshDatabase;

    // ─── GET /api/jobs ───────────────────────────────────────────────────

    public function test_returns_paginated_open_jobs(): void
    {
        JobPosting::factory()->count(3)->create();

        $response = $this->getJson('/api/jobs');

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(3, 'data')
            ->assertJsonStructure(['meta' => ['current_page', 'last_page', 'per_page', 'total'], 'links']);
    }

    public function test_excludes_closed_jobs(): void
    {
        JobPosting::factory()->closed()->create();
        JobPosting::factory()->create();

        $response = $this->getJson('/api/jobs');

        $response->assertStatus(200)->assertJsonCount(1, 'data');
    }

    public function test_filters_by_work_type(): void
    {
        JobPosting::factory()->create(['work_type' => WorkType::Remote]);
        JobPosting::factory()->create(['work_type' => WorkType::Onsite]);

        $response = $this->getJson('/api/jobs?work_type=remote');

        $response->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.work_type', 'remote');
    }

    // ─── GET /api/jobs?search= ───────────────────────────────────────────

    public function test_search_matches_title(): void
    {
        JobPosting::factory()->create(['title' => ['en' => 'Hiring Senior Backend Developer', 'ar' => 'أ']]);
        JobPosting::factory()->create(['title' => ['en' => 'Hiring Senior UI/UX Designer', 'ar' => 'ب']]);

        $response = $this->getJson('/api/jobs?search=Backend');

        $response->assertStatus(200)->assertJsonCount(1, 'data');
    }

    public function test_search_is_partial_and_case_insensitive(): void
    {
        JobPosting::factory()->create(['title' => ['en' => 'Hiring Senior Backend Developer', 'ar' => 'أ']]);
        JobPosting::factory()->create(['title' => ['en' => 'Hiring Senior UI/UX Designer', 'ar' => 'ب']]);

        $response = $this->getJson('/api/jobs?search=developer');

        $response->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Hiring Senior Backend Developer');
    }

    public function test_search_only_matches_title(): void
    {
        JobPosting::factory()->create([
            'title' => ['en' => 'Hiring Senior UI/UX Designer', 'ar' => 'أ'],
            'location' => ['en' => 'Developer Street, Cairo', 'ar' => 'ب'],
            'description' => ['en' => 'Work alongside our developer team.', 'ar' => 'ج'],
        ]);

        $response = $this->getJson('/api/jobs?search=developer');

        $response->assertStatus(200)->assertJsonCount(0, 'data');
    }

    public function test_empty_search_returns_all_open_jobs(): void
    {
        JobPosting::factory()->create(['title' => ['en' => 'Hiring Senior Backend Developer', 'ar' => 'أ']]);
        JobPosting::factory()->create(['title' => ['en' => 'Hiring Senior UI/UX Designer', 'ar' => 'ب']]);

        $this->getJson('/api/jobs?search=')->assertStatus(200)->assertJsonCount(2, 'data');
        $this->getJson('/api/jobs')->assertStatus(200)->assertJsonCount(2, 'data');
    }

    public function test_search_combines_with_work_type_and_pagination(): void
    {
        JobPosting::factory()->create(['title' => ['en' => 'Hiring Backend Developer', 'ar' => 'أ'], 'work_type' => WorkType::Remote]);
        JobPosting::factory()->create(['title' => ['en' => 'Hiring Frontend Developer', 'ar' => 'ب'], 'work_type' => WorkType::Remote]);
        JobPosting::factory()->create(['title' => ['en' => 'Hiring Mobile Developer', 'ar' => 'ج'], 'work_type' => WorkType::Onsite]);
        JobPosting::factory()->create(['title' => ['en' => 'Hiring UI/UX Designer', 'ar' => 'د'], 'work_type' => WorkType::Remote]);
        JobPosting::factory()->closed()->create(['title' => ['en' => 'Hiring QA Developer', 'ar' => 'ه'], 'work_type' => WorkType::Remote]);

        $response = $this->getJson('/api/jobs?search=developer&work_type=remote&per_page=1');

        $response->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.work_type', 'remote')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonStructure(['success', 'data', 'meta' => ['current_page', 'last_page', 'per_page', 'total'], 'links']);
    }

    public function test_job_card_includes_applicants_count(): void
    {
        $job = JobPosting::factory()->create();
        JobApplication::factory()->count(2)->create(['job_posting_id' => $job->id]);

        $response = $this->getJson('/api/jobs');

        $response->assertStatus(200)->assertJsonPath('data.0.applicants_count', 2);
    }

    public function test_does_not_require_authentication_for_index(): void
    {
        $this->getJson('/api/jobs')->assertStatus(200);
    }

    // ─── GET /api/jobs/{slug} ────────────────────────────────────────────

    public function test_show_returns_full_job_detail(): void
    {
        $job = JobPosting::factory()->create([
            'title' => ['en' => 'Hiring Senior Backend Developer', 'ar' => 'عربي'],
            'min_qualifications' => ['en' => ['A', 'B'], 'ar' => ['أ', 'ب']],
        ]);

        $response = $this->getJson("/api/jobs/{$job->slug}");

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.job.title', 'Hiring Senior Backend Developer')
            ->assertJsonPath('data.job.min_qualifications', ['A', 'B']);
    }

    public function test_show_includes_related_jobs_excluding_self(): void
    {
        $job = JobPosting::factory()->create();
        JobPosting::factory()->count(2)->create();

        $response = $this->getJson("/api/jobs/{$job->slug}");

        $response->assertStatus(200)->assertJsonCount(2, 'data.related_jobs');
    }

    public function test_show_returns_404_for_unknown_slug(): void
    {
        $this->getJson('/api/jobs/does-not-exist')->assertStatus(404);
    }

    public function test_show_returns_404_for_closed_job(): void
    {
        $job = JobPosting::factory()->closed()->create();

        $this->getJson("/api/jobs/{$job->slug}")->assertStatus(404);
    }

    // ─── POST /api/jobs/{slug}/apply ─────────────────────────────────────

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'full_name' => 'Jane Doe',
            'phone_number' => '+201234567890',
        ], $overrides);
    }

    public function test_valid_application_is_stored_with_cv(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');
        $job = JobPosting::factory()->create();

        $response = $this->postJson("/api/jobs/{$job->slug}/apply", [
            ...$this->validPayload(),
            'cv' => UploadedFile::fake()->create('resume.pdf', 500, 'application/pdf'),
        ]);

        $response->assertStatus(201)->assertJsonPath('success', true);

        $this->assertDatabaseHas('job_applications', [
            'job_posting_id' => $job->id,
            'full_name' => 'Jane Doe',
        ]);

        $application = JobApplication::first();
        $this->assertCount(1, $application->getMedia('cv'));
    }

    public function test_cv_is_required(): void
    {
        $job = JobPosting::factory()->create();

        $this->postJson("/api/jobs/{$job->slug}/apply", $this->validPayload())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cv']);
    }

    public function test_rejects_non_document_cv(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');
        $job = JobPosting::factory()->create();

        $this->postJson("/api/jobs/{$job->slug}/apply", [
            ...$this->validPayload(),
            'cv' => UploadedFile::fake()->image('resume.jpg'),
        ])->assertStatus(422)->assertJsonValidationErrors(['cv']);
    }

    public function test_full_name_and_phone_are_required(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');
        $job = JobPosting::factory()->create();

        $this->postJson("/api/jobs/{$job->slug}/apply", [
            'cv' => UploadedFile::fake()->create('resume.pdf', 500, 'application/pdf'),
        ])->assertStatus(422)->assertJsonValidationErrors(['full_name', 'phone_number']);
    }

    public function test_apply_returns_404_for_unknown_job(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');

        $this->postJson('/api/jobs/does-not-exist/apply', [
            ...$this->validPayload(),
            'cv' => UploadedFile::fake()->create('resume.pdf', 500, 'application/pdf'),
        ])->assertStatus(404);
    }

    public function test_does_not_require_authentication_for_apply(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');
        $job = JobPosting::factory()->create();

        $this->postJson("/api/jobs/{$job->slug}/apply", [
            ...$this->validPayload(),
            'cv' => UploadedFile::fake()->create('resume.pdf', 500, 'application/pdf'),
        ])->assertStatus(201);
    }
}
