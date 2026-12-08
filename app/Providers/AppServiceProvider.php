<?php

namespace App\Providers;

use App\Content\WebsiteContentDefinitions;
use App\Contracts\PhoneVerificationProviderInterface;
use App\Mail\Transport\MicrosoftGraphTransport;
use App\Models\Admin;
use App\Models\Blog;
use App\Models\BlogCategory;
use App\Models\ContactMessage;
use App\Models\Destination;
use App\Models\Driver;
use App\Models\DriverCashHandover;
use App\Models\DriverMonthlyStatement;
use App\Models\DriverSettlementEntry;
use App\Models\Faq;
use App\Models\FaqCategory;
use App\Models\Interest;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyBookingChild;
use App\Models\JourneyContentItem;
use App\Models\JourneyCustomerCollection;
use App\Models\JourneyDeparture;
use App\Models\JourneyDepartureExpense;
use App\Models\JourneyGalleryImage;
use App\Models\JourneyPricingSetting;
use App\Models\JourneyReview;
use App\Models\JourneyReviewPhoto;
use App\Models\NewsletterSubscriber;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use App\Models\Testimonial;
use App\Models\TourGuide;
use App\Models\TransportationBooking;
use App\Models\TransportationBookingAssignment;
use App\Models\TransportationCollectionRefund;
use App\Models\TransportationCustomerCollection;
use App\Models\TransportationSetting;
use App\Models\User;
use App\Policies\BlogCategoryPolicy;
use App\Policies\BlogPolicy;
use App\Policies\ContactMessagePolicy;
use App\Policies\DestinationPolicy;
use App\Policies\DriverCashHandoverPolicy;
use App\Policies\DriverMonthlyStatementPolicy;
use App\Policies\DriverPolicy;
use App\Policies\DriverSettlementEntryPolicy;
use App\Policies\FaqCategoryPolicy;
use App\Policies\FaqPolicy;
use App\Policies\InterestPolicy;
use App\Policies\JourneyDeparturePolicy;
use App\Policies\JourneyPolicy;
use App\Policies\JourneyPricingSettingPolicy;
use App\Policies\NewsletterSubscriberPolicy;
use App\Policies\PagePolicy;
use App\Policies\PageSectionItemPolicy;
use App\Policies\PageSectionPolicy;
use App\Policies\TestimonialPolicy;
use App\Policies\TransportationBookingPolicy;
use App\Policies\TransportationCollectionRefundPolicy;
use App\Policies\TransportationCustomerCollectionPolicy;
use App\Policies\TransportationSettingPolicy;
use App\Services\Journeys\JourneyDashboardFinancials;
use App\Services\Journeys\JourneyOperationalQueries;
use App\Services\Phone\Providers\TwilioVerifyProvider;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use App\Support\Media\SanitizeUploadedSvg;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(JourneyOperationalQueries::class);
        $this->app->scoped(JourneyDashboardFinancials::class);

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
        $this->invalidateOperationalOverviewAfterChanges();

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

        /*
         * Every SVG the media library stores is rewritten with its
         * sanitized form the moment it is added — see SanitizeUploadedSvg.
         * Registered here rather than on an upload field because `addMedia()`
         * is reached from the admin panel, the seeders and the tests alike,
         * and an SVG served from a public disk is a same-origin document.
         */
        Event::listen(MediaHasBeenAddedEvent::class, [SanitizeUploadedSvg::class, 'handle']);

        Gate::policy(Page::class, PagePolicy::class);
        Gate::policy(PageSection::class, PageSectionPolicy::class);
        Gate::policy(Blog::class, BlogPolicy::class);
        Gate::policy(BlogCategory::class, BlogCategoryPolicy::class);
        Gate::policy(Faq::class, FaqPolicy::class);
        Gate::policy(FaqCategory::class, FaqCategoryPolicy::class);
        Gate::policy(ContactMessage::class, ContactMessagePolicy::class);
        Gate::policy(PageSectionItem::class, PageSectionItemPolicy::class);
        Gate::policy(Testimonial::class, TestimonialPolicy::class);
        Gate::policy(NewsletterSubscriber::class, NewsletterSubscriberPolicy::class);
        Gate::policy(Journey::class, JourneyPolicy::class);
        Gate::policy(Destination::class, DestinationPolicy::class);
        Gate::policy(Interest::class, InterestPolicy::class);
        Gate::policy(Driver::class, DriverPolicy::class);
        Gate::policy(TransportationBooking::class, TransportationBookingPolicy::class);
        // The financial ledger's own families. Recording that money
        // changed hands, and settling what a driver owes or is owed, are
        // separate jobs from dispatching cars — see each policy.
        Gate::policy(TransportationCustomerCollection::class, TransportationCustomerCollectionPolicy::class);
        Gate::policy(TransportationCollectionRefund::class, TransportationCollectionRefundPolicy::class);
        Gate::policy(DriverCashHandover::class, DriverCashHandoverPolicy::class);
        Gate::policy(DriverSettlementEntry::class, DriverSettlementEntryPolicy::class);
        Gate::policy(DriverMonthlyStatement::class, DriverMonthlyStatementPolicy::class);
        Gate::policy(TransportationSetting::class, TransportationSettingPolicy::class);

        // Journey pricing and operations, each its own family. Setting what
        // journeys sell for is commercial; merging bookings onto a van is
        // dispatch. Neither should follow from the other, or from being able
        // to edit a journey's content — see each policy.
        Gate::policy(JourneyPricingSetting::class, JourneyPricingSettingPolicy::class);
        Gate::policy(JourneyDeparture::class, JourneyDeparturePolicy::class);

        Relation::enforceMorphMap([
            'user' => User::class,
            'admin' => Admin::class,
            'page' => Page::class,
            'page_section' => PageSection::class,
            'page_section_item' => PageSectionItem::class,
            'blog' => Blog::class,
            // The FAQ catalogue: its rows are subjects of the content
            // import's translation ledger (see SeededTranslations), which
            // records what it has already offered each row by morph alias.
            'faq' => Faq::class,
            'faq_category' => FaqCategory::class,
            'testimonial' => Testimonial::class,
            'newsletter_subscriber' => NewsletterSubscriber::class,
            'journey' => Journey::class,
            'journey_content_item' => JourneyContentItem::class,
            'journey_gallery_image' => JourneyGalleryImage::class,
            'destination' => Destination::class,
            'interest' => Interest::class,
            // The transportation module's rows are subjects and causers of
            // the administrative activity trail (see the actions in
            // App\Actions\Transportation), so they need an alias here —
            // enforceMorphMap() refuses an unmapped class outright.
            'driver' => Driver::class,
            'transportation_booking' => TransportationBooking::class,
            'transportation_booking_assignment' => TransportationBookingAssignment::class,
            'transportation_customer_collection' => TransportationCustomerCollection::class,
            'transportation_collection_refund' => TransportationCollectionRefund::class,
            'driver_cash_handover' => DriverCashHandover::class,
            'driver_settlement_entry' => DriverSettlementEntry::class,
            'driver_monthly_statement' => DriverMonthlyStatement::class,
            'transportation_setting' => TransportationSetting::class,
            // The journey booking module's rows, for the same reason: they
            // are subjects of the activity trail, and a booking's own
            // photographs are media attached to it by morph alias — an
            // unmapped class is refused outright.
            'tour_guide' => TourGuide::class,
            'journey_booking' => JourneyBooking::class,
            'journey_booking_child' => JourneyBookingChild::class,
            'journey_customer_collection' => JourneyCustomerCollection::class,
            'journey_review' => JourneyReview::class,
            'journey_review_photo' => JourneyReviewPhoto::class,
            // The cost-based pricing model's own rows: a departure is a
            // subject of the activity trail (every merge, vehicle change and
            // recorded cost is logged against it), and the settings row is
            // the subject of the exchange-rate trail.
            'journey_departure' => JourneyDeparture::class,
            'journey_pricing_setting' => JourneyPricingSetting::class,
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

        /*
         * Guest transportation requests. Tighter than the other public forms
         * and limited per day as well as per minute: every submission creates
         * an operational record a dispatcher has to read and answer, so the
         * cost of a flood is somebody's afternoon rather than a wasted row.
         */
        RateLimiter::for('transportation-booking', function (Request $request): array {
            return [
                Limit::perMinute(5)->by($request->ip()),
                Limit::perDay(30)->by($request->ip()),
            ];
        });

        /*
         * Guest journey requests, and the price quote the booking form asks
         * for just before one. The same reasoning as transfers: a submission
         * is an operational record somebody has to answer. The quote shares
         * the limiter because it is the step immediately before, and a
         * flood of either costs the same afternoon.
         */
        RateLimiter::for('journey-booking', function (Request $request): array {
            /*
             * The local demonstration environment is the exception: one
             * person configuring prices and re-quoting answers hundreds of
             * requests an hour from a single address, and the operational
             * daily cap stops the demonstration rather than an abuser. The
             * raised figures are still bounded, and the branch is decided by
             * APP_ENV, so a production deployment keeps 10 and 60.
             */
            [$perMinute, $perDay] = app()->environment('local') ? [120, 2000] : [10, 60];

            return [
                Limit::perMinute($perMinute)->by($request->ip()),
                Limit::perDay($perDay)->by($request->ip()),
            ];
        });

        /*
         * The transfer form's address lookups. Generous, because a guest
         * typing a hotel name legitimately produces a request per few
         * keystrokes and the picker debounces rather than throttles — but
         * bounded per address, so one visitor cannot spend the whole
         * provider budget the geocoding service itself guards.
         */
        RateLimiter::for('geocoding', function (Request $request): array {
            return [
                Limit::perMinute(30)->by($request->ip()),
                Limit::perDay(600)->by($request->ip()),
            ];
        });

        /*
         * The customer review page. Looser than a booking, because a
         * customer reloading their own link is ordinary — but bounded, and
         * keyed by the token rather than only the address, so one link
         * cannot be hammered from a rotating address pool to brute-force
         * tokens or to resubmit a review repeatedly.
         */
        RateLimiter::for('journey-review', function (Request $request): array {
            return [
                Limit::perMinute(20)->by($request->ip()),
                Limit::perMinute(10)->by((string) $request->route('token')),
            ];
        });
    }

    /** Keep same-request Livewire renders current after actions change their source records. */
    private function invalidateOperationalOverviewAfterChanges(): void
    {
        $models = [
            Journey::class, JourneyBooking::class, JourneyBookingChild::class,
            JourneyDeparture::class, JourneyDepartureExpense::class, JourneyCustomerCollection::class,
            Driver::class, DriverCashHandover::class, DriverSettlementEntry::class,
            TransportationBooking::class, TransportationCustomerCollection::class, TransportationCollectionRefund::class,
        ];
        foreach ($models as $model) {
            foreach (['saved', 'deleted', 'restored'] as $event) {
                Event::listen("eloquent.{$event}: {$model}", function (): void {
                    foreach ([JourneyOperationalQueries::class, JourneyDashboardFinancials::class] as $service) {
                        if ($this->app->resolved($service)) {
                            $this->app->make($service)->flush();
                        }
                    }
                });
            }
        }
    }
}
