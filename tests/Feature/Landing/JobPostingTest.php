<?php

namespace Tests\Feature\Landing;

use App\Enums\JobStatus;
use App\Models\JobPosting;
use Database\Seeders\CareerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class JobPostingTest extends TestCase
{
    use RefreshDatabase;

    public function test_factory_creates_valid_job_posting(): void
    {
        $job = JobPosting::factory()->create();

        $this->assertDatabaseHas('job_postings', ['id' => $job->id]);
        $this->assertNotEmpty($job->getTranslation('title', 'en'));
    }

    public function test_title_and_qualifications_are_translatable(): void
    {
        $job = JobPosting::factory()->create([
            'title' => ['en' => 'English Title', 'ar' => 'عنوان عربي'],
            'min_qualifications' => ['en' => ['A'], 'ar' => ['أ']],
        ]);

        $this->assertSame('English Title', $job->fresh()->getTranslation('title', 'en'));
        $this->assertSame(['أ'], $job->fresh()->getTranslation('min_qualifications', 'ar'));
    }

    public function test_work_type_and_status_are_cast_to_enums(): void
    {
        $job = JobPosting::factory()->closed()->create();

        $this->assertInstanceOf(JobStatus::class, $job->fresh()->status);
        $this->assertSame(JobStatus::Closed, $job->fresh()->status);
    }

    public function test_open_scope_excludes_closed_jobs(): void
    {
        JobPosting::factory()->create();
        JobPosting::factory()->closed()->create();

        $this->assertSame(1, JobPosting::open()->count());
    }

    public function test_soft_deletes_are_supported(): void
    {
        $job = JobPosting::factory()->create();

        $job->delete();

        $this->assertSoftDeleted('job_postings', ['id' => $job->id]);
    }

    public function test_seeder_creates_three_open_jobs(): void
    {
        $this->seed(CareerSeeder::class);

        $this->assertSame(3, JobPosting::open()->count());
    }

    public function test_seeder_is_idempotent(): void
    {
        $this->seed(CareerSeeder::class);
        $countBefore = JobPosting::count();

        $this->seed(CareerSeeder::class);
        $countAfter = JobPosting::count();

        $this->assertSame($countBefore, $countAfter);
    }
}
