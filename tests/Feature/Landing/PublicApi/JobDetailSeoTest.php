<?php

namespace Tests\Feature\Landing\PublicApi;

use App\Models\JobPosting;
use App\Models\Page;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GET /api/jobs/{slug} — title/content/meta come from the JobPosting record
 * itself (with deterministic fallbacks), never from a CMS Page per job.
 */
class JobDetailSeoTest extends TestCase
{
    use RefreshDatabase;

    public function test_detail_exposes_title_content_and_meta_from_the_job_posting(): void
    {
        $job = JobPosting::factory()->create([
            'slug' => 'senior-uiux-designer',
            'title' => ['en' => 'Hiring Senior UI/UX Designer', 'ar' => 'مطلوب مصمم UI/UX أول'],
            'description' => ['en' => 'Lead the end-to-end design process.', 'ar' => 'قُد عملية التصميم من الألف إلى الياء.'],
        ]);

        $response = $this->getJson('/api/jobs/senior-uiux-designer')->assertOk();

        $response
            ->assertJsonPath('data.job.title', 'Hiring Senior UI/UX Designer')
            ->assertJsonPath('data.job.content', 'Lead the end-to-end design process.')
            ->assertJsonPath('data.job.description', 'Lead the end-to-end design process.')
            ->assertJsonPath('data.job.meta_title', 'Hiring Senior UI/UX Designer')
            ->assertJsonPath('data.job.meta_description', 'Lead the end-to-end design process.');

        $this->assertSame(0, Page::query()->count());
        $this->assertNull($job->fresh()->getRawOriginal('meta_title'));
        $this->assertNull($job->fresh()->getRawOriginal('meta_description'));
    }

    public function test_meta_overrides_win_when_configured(): void
    {
        $job = JobPosting::factory()->create([
            'title' => ['en' => 'Hiring Backend Developer', 'ar' => 'مطلوب مطور'],
            'description' => ['en' => 'Build APIs.', 'ar' => 'ابنِ الواجهات.'],
            'meta_title' => ['en' => 'Backend Developer Job in Cairo | Example Site', 'ar' => 'وظيفة مطور باك إند في القاهرة'],
            'meta_description' => ['en' => 'Apply for the Backend Developer role.', 'ar' => 'قدّم لوظيفة مطور الباك إند.'],
        ]);

        $this->getJson("/api/jobs/{$job->slug}")->assertOk()
            ->assertJsonPath('data.job.title', 'Hiring Backend Developer')
            ->assertJsonPath('data.job.meta_title', 'Backend Developer Job in Cairo | Example Site')
            ->assertJsonPath('data.job.meta_description', 'Apply for the Backend Developer role.');

        $this->getJson("/api/jobs/{$job->slug}?lang=ar")->assertOk()
            ->assertJsonPath('data.job.title', 'مطلوب مطور')
            ->assertJsonPath('data.job.content', 'ابنِ الواجهات.')
            ->assertJsonPath('data.job.meta_title', 'وظيفة مطور باك إند في القاهرة')
            ->assertJsonPath('data.job.meta_description', 'قدّم لوظيفة مطور الباك إند.');
    }

    public function test_blank_override_for_one_locale_falls_back_only_for_that_locale(): void
    {
        $job = JobPosting::factory()->create([
            'title' => ['en' => 'Hiring Frontend Developer', 'ar' => 'مطلوب مطور واجهات'],
            'description' => ['en' => 'Ship UI.', 'ar' => 'اشحن الواجهات.'],
            'meta_title' => ['en' => 'Frontend | Example Site', 'ar' => ''],
            'meta_description' => ['en' => '', 'ar' => 'وصف عربي مخصص'],
        ]);

        $this->getJson("/api/jobs/{$job->slug}")->assertOk()
            ->assertJsonPath('data.job.meta_title', 'Frontend | Example Site')
            ->assertJsonPath('data.job.meta_description', 'Ship UI.');

        $this->getJson("/api/jobs/{$job->slug}?lang=ar")->assertOk()
            ->assertJsonPath('data.job.meta_title', 'مطلوب مطور واجهات')
            ->assertJsonPath('data.job.meta_description', 'وصف عربي مخصص');
    }

    public function test_fallback_meta_description_is_a_stripped_and_truncated_description(): void
    {
        $long = '<p>'.str_repeat('Design systems at scale. ', 20).'</p>';
        $job = JobPosting::factory()->create([
            'description' => ['en' => $long, 'ar' => "  سطر  أول\n\nسطر ثانٍ  "],
        ]);

        $en = $this->getJson("/api/jobs/{$job->slug}")->assertOk()->json('data.job.meta_description');
        $this->assertStringNotContainsString('<p>', $en);
        $this->assertStringEndsWith('…', $en);
        $this->assertLessThanOrEqual(161, mb_strlen($en));
        $this->assertStringStartsWith('Design systems at scale.', $en);

        $this->getJson("/api/jobs/{$job->slug}?lang=ar")->assertOk()
            ->assertJsonPath('data.job.meta_description', 'سطر أول سطر ثانٍ');
    }

    /** `description` already answered '' for a missing translation before this change; `content` mirrors it exactly. */
    public function test_job_without_description_keeps_the_existing_empty_description_and_has_null_meta_description(): void
    {
        $job = JobPosting::factory()->create(['description' => null]);

        $this->getJson("/api/jobs/{$job->slug}")->assertOk()
            ->assertJsonPath('data.job.content', '')
            ->assertJsonPath('data.job.description', '')
            ->assertJsonPath('data.job.meta_description', null)
            ->assertJsonPath('data.job.meta_title', $job->getTranslation('title', 'en'));
    }

    public function test_existing_detail_keys_are_preserved_and_new_ones_are_additive(): void
    {
        $job = JobPosting::factory()->create();
        JobPosting::factory()->count(2)->create();

        $response = $this->getJson("/api/jobs/{$job->slug}")->assertOk();

        $this->assertSame(['job', 'related_jobs'], array_keys($response->json('data')));
        $this->assertSame([
            'id', 'slug', 'title', 'location', 'work_type', 'employment_type', 'company_about',
            'description', 'content', 'min_qualifications', 'preferred_qualifications',
            'meta_title', 'meta_description', 'applicants_count', 'posted_at',
        ], array_keys($response->json('data.job')));
        $this->assertCount(2, $response->json('data.related_jobs'));
        $this->assertSame(
            ['id', 'slug', 'title', 'location', 'work_type', 'employment_type', 'short_description', 'applicants_count', 'posted_at'],
            array_keys($response->json('data.related_jobs.0')),
        );
    }

    public function test_closed_and_soft_deleted_jobs_are_still_hidden(): void
    {
        $closed = JobPosting::factory()->closed()->create(['meta_title' => ['en' => 'Closed', 'ar' => 'مغلقة']]);
        $deleted = JobPosting::factory()->create();
        $deleted->delete();

        $this->getJson("/api/jobs/{$closed->slug}")->assertNotFound();
        $this->getJson("/api/jobs/{$deleted->slug}")->assertNotFound();
        $this->getJson('/api/jobs/nope')->assertNotFound();
    }

    public function test_seo_fields_are_translatable_and_nullable_on_the_model(): void
    {
        $job = JobPosting::factory()->create();
        $this->assertNull($job->fresh()->getRawOriginal('meta_title'));

        $job->update(['meta_title' => ['en' => 'EN meta', 'ar' => 'ميتا عربي']]);

        $this->assertSame('EN meta', $job->fresh()->getTranslation('meta_title', 'en'));
        $this->assertSame('ميتا عربي', $job->fresh()->getTranslation('meta_title', 'ar'));
        $this->assertSame('EN meta', $job->fresh()->resolvedMetaTitle('en'));
    }
}
