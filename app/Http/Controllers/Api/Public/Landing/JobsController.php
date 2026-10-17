<?php

namespace App\Http\Controllers\Api\Public\Landing;

use App\Enums\JobStatus;
use App\Enums\WorkType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Public\Landing\JobApplicationRequest;
use App\Http\Resources\Api\Public\Landing\JobDetailResource;
use App\Http\Resources\Api\Public\Landing\JobResource;
use App\Models\JobApplication;
use App\Models\JobPosting;
use App\Services\Pages\JobsListingPageContent;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class JobsController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly JobsListingPageContent $listingPage) {}

    /**
     * The paginated job list keeps its established data/meta/links envelope;
     * the listing page's own CMS title/content/meta (from the single `jobs`
     * Website Content page) rides alongside under a top-level `page` key and
     * has no effect on the JobPosting query, search or pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min((int) $request->integer('per_page', 10), 50);

        $query = JobPosting::withCount('applications')->where('status', JobStatus::Open);

        if ($request->filled('work_type') && in_array($request->string('work_type')->toString(), array_column(WorkType::cases(), 'value'), true)) {
            $query->where('work_type', $request->string('work_type')->toString());
        }

        if ($request->filled('search')) {
            // `title` is a translatable JSON column; MySQL compares JSON as utf8mb4_bin,
            // so wrap in LOWER() to keep the match case-insensitive.
            $search = mb_strtolower($request->string('search')->toString());
            $query->whereRaw('LOWER(title) LIKE ?', ["%{$search}%"]);
        }

        $jobs = $query->orderByDesc('posted_at')->orderBy('sort_order')->paginate($perPage);

        return $this->paginatedResponse(JobResource::collection($jobs), extra: [
            'page' => $this->listingPage->payload(),
        ]);
    }

    public function show(string $slug): JsonResponse
    {
        $job = JobPosting::withCount('applications')
            ->where('slug', $slug)
            ->where('status', JobStatus::Open)
            ->first();

        if (! $job) {
            return $this->errorResponse('Job not found.', [], 404);
        }

        $relatedJobs = JobPosting::withCount('applications')
            ->where('status', JobStatus::Open)
            ->where('id', '!=', $job->id)
            ->orderByDesc('posted_at')
            ->limit(3)
            ->get();

        return $this->successResponse([
            'job' => new JobDetailResource($job),
            'related_jobs' => JobResource::collection($relatedJobs),
        ]);
    }

    public function apply(JobApplicationRequest $request, string $slug): JsonResponse
    {
        $job = JobPosting::where('slug', $slug)->where('status', JobStatus::Open)->first();

        if (! $job) {
            return $this->errorResponse('Job not found.', [], 404);
        }

        $application = JobApplication::create([
            'job_posting_id' => $job->id,
            ...$request->safe()->except('cv'),
        ]);

        $application->addMediaFromRequest('cv')->toMediaCollection('cv');

        return $this->successResponse(null, 'Your application has been submitted successfully.', 201);
    }
}
