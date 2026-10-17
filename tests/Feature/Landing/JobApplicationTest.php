<?php

namespace Tests\Feature\Landing;

use App\Enums\JobApplicationStatus;
use App\Models\JobApplication;
use App\Models\JobPosting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class JobApplicationTest extends TestCase
{
    use RefreshDatabase;

    public function test_factory_creates_valid_application_linked_to_a_job(): void
    {
        $application = JobApplication::factory()->create();

        $this->assertDatabaseHas('job_applications', ['id' => $application->id]);
        $this->assertNotNull($application->job_posting_id);
    }

    public function test_belongs_to_job_posting(): void
    {
        $job = JobPosting::factory()->create();
        $application = JobApplication::factory()->create(['job_posting_id' => $job->id]);

        $this->assertTrue($application->jobPosting->is($job));
    }

    public function test_status_defaults_to_new_and_casts_to_enum(): void
    {
        $application = JobApplication::factory()->create();

        $this->assertInstanceOf(JobApplicationStatus::class, $application->fresh()->status);
        $this->assertSame(JobApplicationStatus::New, $application->fresh()->status);
    }

    public function test_soft_deletes_are_supported(): void
    {
        $application = JobApplication::factory()->create();

        $application->delete();

        $this->assertSoftDeleted('job_applications', ['id' => $application->id]);
    }

    public function test_deleting_job_posting_cascades_to_applications(): void
    {
        $job = JobPosting::factory()->create();
        $application = JobApplication::factory()->create(['job_posting_id' => $job->id]);

        $job->forceDelete();

        $this->assertDatabaseMissing('job_applications', ['id' => $application->id]);
    }
}
