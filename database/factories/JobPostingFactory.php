<?php

namespace Database\Factories;

use App\Enums\EmploymentType;
use App\Enums\JobStatus;
use App\Enums\WorkType;
use App\Models\JobPosting;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<JobPosting>
 */
class JobPostingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $titleEn = 'Hiring '.fake()->unique()->jobTitle();

        return [
            'title' => ['en' => $titleEn, 'ar' => fake()->words(3, true)],
            'slug' => Str::slug($titleEn),
            'location' => ['en' => 'Cairo, Egypt', 'ar' => 'القاهرة، مصر'],
            'work_type' => WorkType::Onsite,
            'employment_type' => EmploymentType::FullTime,
            'company_about' => ['en' => fake()->paragraph(), 'ar' => fake()->paragraph()],
            'description' => ['en' => fake()->paragraph(), 'ar' => fake()->paragraph()],
            'min_qualifications' => [
                'en' => [fake()->sentence(), fake()->sentence()],
                'ar' => [fake()->sentence(), fake()->sentence()],
            ],
            'preferred_qualifications' => [
                'en' => [fake()->sentence()],
                'ar' => [fake()->sentence()],
            ],
            'status' => JobStatus::Open,
            'posted_at' => now(),
            'sort_order' => 0,
        ];
    }

    public function closed(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => JobStatus::Closed,
        ]);
    }
}
