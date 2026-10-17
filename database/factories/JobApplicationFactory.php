<?php

namespace Database\Factories;

use App\Enums\JobApplicationStatus;
use App\Models\JobApplication;
use App\Models\JobPosting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<JobApplication>
 */
class JobApplicationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'job_posting_id' => JobPosting::factory(),
            'full_name' => fake()->name(),
            'phone_number' => '+20'.fake()->numerify('##########'),
            'linkedin_url' => 'https://linkedin.com/in/'.fake()->userName(),
            'expected_salary' => (string) fake()->numberBetween(15000, 60000),
            'notice_period' => fake()->randomElement(['Immediate', '2 weeks', '1 month']),
            'notify_future_openings' => fake()->boolean(),
            'status' => JobApplicationStatus::New,
        ];
    }

    public function reviewed(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => JobApplicationStatus::Reviewed,
            'reviewed_at' => now(),
        ]);
    }
}
