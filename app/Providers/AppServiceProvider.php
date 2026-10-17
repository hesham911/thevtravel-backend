<?php

namespace App\Providers;

use App\Content\WebsiteContentDefinitions;
use App\Contracts\PhoneVerificationProviderInterface;
use App\Mail\Transport\MicrosoftGraphTransport;
use App\Models\Admin;
use App\Models\Blog;
use App\Models\BlogCategory;
use App\Models\Booking;
use App\Models\ContactMessage;
use App\Models\Faq;
use App\Models\FaqCategory;
use App\Models\JobApplication;
use App\Models\JobPosting;
use App\Models\NewsletterSubscriber;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use App\Models\Project;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\TeamMember;
use App\Models\Testimonial;
use App\Models\User;
use App\Policies\BlogCategoryPolicy;
use App\Policies\BlogPolicy;
use App\Policies\BookingPolicy;
use App\Policies\ContactMessagePolicy;
use App\Policies\FaqCategoryPolicy;
use App\Policies\FaqPolicy;
use App\Policies\JobApplicationPolicy;
use App\Policies\JobPostingPolicy;
use App\Policies\NewsletterSubscriberPolicy;
use App\Policies\PagePolicy;
use App\Policies\PageSectionItemPolicy;
use App\Policies\PageSectionPolicy;
use App\Policies\ProjectPolicy;
use App\Policies\ServiceCategoryPolicy;
use App\Policies\ServicePolicy;
use App\Policies\TeamMemberPolicy;
use App\Policies\TestimonialPolicy;
use App\Services\Phone\Providers\TwilioVerifyProvider;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(PhoneVerificationProviderInterface::class, function () {
            $provider = config('phone.default_provider', 'twilio_verify');

            return match ($provider) {
                'twilio_verify' => new TwilioVerifyProvider,
                default => throw new \InvalidArgumentException("Unknown phone verification provider: [{$provider}]."),
            };
        });

        $this->app->singleton(ContentDefinitionRegistry::class, function (): ContentDefinitionRegistry {
            $registry = new ContentDefinitionRegistry;

            foreach (WebsiteContentDefinitions::all() as $page) {
                $registry->register($page);
            }

            return $registry;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        VerifyEmail::createUrlUsing(function (object $notifiable): string {
            return URL::temporarySignedRoute(
                'public.auth.verify-email',
                now()->addMinutes(60),
                ['id' => $notifiable->getKey(), 'hash' => sha1($notifiable->getEmailForVerification())]
            );
        });

        ResetPassword::createUrlUsing(function (User $user, string $token): string {
            $base = rtrim((string) config('auth_features.password_reset.frontend_url', 'http://localhost:3000'), '/');
            $path = config('auth_features.password_reset.path', '/reset-password');

            return $base.$path.'?token='.$token.'&email='.urlencode($user->email);
        });

        Mail::extend('microsoft-graph', function (): MicrosoftGraphTransport {
            $credentials = config('services.microsoft_graph');

            $requiredVariables = [
                'tenant_id' => 'MICROSOFT_TENANT_ID',
                'client_id' => 'MICROSOFT_CLIENT_ID',
                'client_secret' => 'MICROSOFT_CLIENT_SECRET',
            ];

            foreach ($requiredVariables as $key => $variable) {
                if (blank($credentials[$key] ?? null)) {
                    throw new \InvalidArgumentException("The microsoft-graph mailer needs {$variable} to be set.");
                }
            }

            return new MicrosoftGraphTransport(
                tenantId: $credentials['tenant_id'],
                clientId: $credentials['client_id'],
                clientSecret: $credentials['client_secret'],
            );
        });

        Gate::policy(Page::class, PagePolicy::class);
        Gate::policy(PageSection::class, PageSectionPolicy::class);
        Gate::policy(Blog::class, BlogPolicy::class);
        Gate::policy(BlogCategory::class, BlogCategoryPolicy::class);
        Gate::policy(Faq::class, FaqPolicy::class);
        Gate::policy(FaqCategory::class, FaqCategoryPolicy::class);
        Gate::policy(ContactMessage::class, ContactMessagePolicy::class);
        Gate::policy(PageSectionItem::class, PageSectionItemPolicy::class);
        Gate::policy(ServiceCategory::class, ServiceCategoryPolicy::class);
        Gate::policy(Service::class, ServicePolicy::class);
        Gate::policy(Project::class, ProjectPolicy::class);
        Gate::policy(TeamMember::class, TeamMemberPolicy::class);
        Gate::policy(Testimonial::class, TestimonialPolicy::class);
        Gate::policy(NewsletterSubscriber::class, NewsletterSubscriberPolicy::class);
        Gate::policy(JobPosting::class, JobPostingPolicy::class);
        Gate::policy(JobApplication::class, JobApplicationPolicy::class);
        Gate::policy(Booking::class, BookingPolicy::class);

        Relation::enforceMorphMap([
            'user' => User::class,
            'admin' => Admin::class,
            'page' => Page::class,
            'page_section' => PageSection::class,
            'page_section_item' => PageSectionItem::class,
            'blog' => Blog::class,
            'service_category' => ServiceCategory::class,
            'service' => Service::class,
            'project' => Project::class,
            'team_member' => TeamMember::class,
            'testimonial' => Testimonial::class,
            'newsletter_subscriber' => NewsletterSubscriber::class,
            'job_posting' => JobPosting::class,
            'job_application' => JobApplication::class,
            'booking' => Booking::class,
        ]);

        // Limits per email+IP so a single actor can't flood forgot-password/resend requests.
        RateLimiter::for('otp-request', function (Request $request): Limit {
            $key = strtolower((string) $request->input('email')).'|'.$request->ip();

            return Limit::perMinute(5)->by($key);
        });

        // Tighter limit on OTP/reset-token verification to slow down brute-force guessing.
        RateLimiter::for('otp-verify', function (Request $request): Limit {
            $key = strtolower((string) $request->input('email')).'|'.$request->ip();

            return Limit::perMinute(10)->by($key);
        });

        RateLimiter::for('landing', function (Request $request) {
            return Limit::perMinute(120)->by($request->ip());
        });

        RateLimiter::for('landing-forms', function (Request $request) {
            return Limit::perMinute(10)->by($request->ip());
        });
    }
}
