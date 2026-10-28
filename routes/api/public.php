<?php

use App\Http\Controllers\Api\Public\AnalyticsController;
use App\Http\Controllers\Api\Public\Auth\ChangePasswordController;
use App\Http\Controllers\Api\Public\Auth\EmailVerificationController;
use App\Http\Controllers\Api\Public\Auth\ForgotPasswordController;
use App\Http\Controllers\Api\Public\Auth\LoginController;
use App\Http\Controllers\Api\Public\Auth\LogoutController;
use App\Http\Controllers\Api\Public\Auth\ResendOtpController;
use App\Http\Controllers\Api\Public\Auth\ResetPasswordController;
use App\Http\Controllers\Api\Public\Auth\VerifyOtpController;
use App\Http\Controllers\Api\Public\BlogController;
use App\Http\Controllers\Api\Public\ContactController;
use App\Http\Controllers\Api\Public\FaqController;
use App\Http\Controllers\Api\Public\HomeController;
use App\Http\Controllers\Api\Public\JourneyController;
use App\Http\Controllers\Api\Public\Journeys\JourneyBookingController;
use App\Http\Controllers\Api\Public\Journeys\JourneyPhotoController;
use App\Http\Controllers\Api\Public\Journeys\JourneyReviewController;
use App\Http\Controllers\Api\Public\Locations\LocationController;
use App\Http\Controllers\Api\Public\MarketingPixelController;
use App\Http\Controllers\Api\Public\PageController;
use App\Http\Controllers\Api\Public\PageSectionController;
use App\Http\Controllers\Api\Public\ProfileController;
use App\Http\Controllers\Api\Public\SettingsController;
use App\Http\Controllers\Api\Public\Transportation\TransportationBookingController;
use Illuminate\Support\Facades\Route;

Route::get('/ping', fn () => response()->json(['message' => 'pong']))->name('ping');

Route::prefix('auth')->name('auth.')->group(function (): void {
    Route::post('login', LoginController::class)->name('login');

    Route::post('forgot-password', ForgotPasswordController::class)
        ->middleware('throttle:otp-request')
        ->name('forgot-password');
    Route::post('forgot-password/resend', ResendOtpController::class)
        ->middleware('throttle:otp-request')
        ->name('forgot-password.resend');
    Route::post('forgot-password/verify-otp', VerifyOtpController::class)
        ->middleware('throttle:otp-verify')
        ->name('forgot-password.verify-otp');
    Route::post('reset-password', ResetPasswordController::class)
        ->middleware('throttle:otp-verify')
        ->name('reset-password');

    Route::get('verify-email/{id}/{hash}', [EmailVerificationController::class, 'verify'])
        ->name('verify-email');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('logout', LogoutController::class)->name('logout');
        Route::post('email/verification-notification', [EmailVerificationController::class, 'send'])
            ->name('email.send');
        Route::post('change-password', ChangePasswordController::class)->name('change-password');
    });
});

Route::middleware('auth:sanctum')->name('profile.')->group(function (): void {
    Route::get('profile', [ProfileController::class, 'show'])->name('show');
    Route::patch('profile', [ProfileController::class, 'update'])->name('update');
});

// ── CMS Public Endpoints ──────────────────────────────────────────────────────
Route::get('home', HomeController::class)->name('home');
Route::get('pages/{slug}', [PageController::class, 'show'])->name('pages.show');
Route::get('pages/{page_key}/sections', [PageSectionController::class, 'index'])->name('pages.sections.index');

// ── Journeys ────────────────────────────────────────────────────────────────
// `filters` is declared before `{slug}` on purpose: otherwise it would be
// read as the slug of a journey called "filters".
Route::get('journeys', [JourneyController::class, 'index'])->name('journeys.index');
Route::get('journeys/filters', [JourneyController::class, 'filters'])->name('journeys.filters');
Route::get('journeys/{slug}', [JourneyController::class, 'show'])->name('journeys.show');
// Published reviews only, and the collage of those that carry photographs
// a moderator has approved. Both read Journey::publishedReviews, so nothing
// pending, hidden or rejected can reach a visitor through either.
Route::get('journeys/{slug}/reviews', [JourneyController::class, 'reviews'])->name('journeys.reviews');
Route::get('journeys/{slug}/traveler-moments', [JourneyController::class, 'travelerMoments'])->name('journeys.traveler-moments');
Route::get('blog-categories', [BlogController::class, 'categories'])->name('blog-categories.index');
Route::get('blogs', [BlogController::class, 'index'])->name('blogs.index');
Route::get('blogs/{slug}', [BlogController::class, 'show'])->name('blogs.show');
Route::get('faq-categories', [FaqController::class, 'categories'])->name('faq-categories.index');
Route::get('faqs', [FaqController::class, 'index'])->name('faqs.index');
Route::get('settings', [SettingsController::class, 'index'])->name('settings.index');
Route::get('marketing/analytics', [AnalyticsController::class, 'index'])->name('marketing.analytics.index');
Route::get('marketing/pixels', [MarketingPixelController::class, 'index'])->name('marketing.pixels.index');
Route::post('contact', [ContactController::class, 'store'])->name('contact.store');
// ── Locations ───────────────────────────────────────────────────────────────
// The geocoding proxy the transfer booking form's location picker uses: a
// place search and a reverse lookup, answered by this application rather
// than by the visitor's browser so the provider sees one identifiable
// caller, the answers are cached for every guest, and no credential is ever
// shipped to a public page. Reads only — nothing here creates a record.
Route::prefix('locations')->name('locations.')->middleware('throttle:geocoding')->group(function (): void {
    Route::get('search', [LocationController::class, 'search'])->name('search');
    Route::get('reverse', [LocationController::class, 'reverse'])->name('reverse');
});

// ── Transportation ──────────────────────────────────────────────────────────
// Guests ask for a car here and get a reference back. There is deliberately
// no public endpoint for changing, confirming or cancelling a request: each
// of those is a conversation with the dispatcher, recorded in the dashboard
// by whoever had it.
Route::post('transportation-bookings', [TransportationBookingController::class, 'store'])
    ->middleware('throttle:transportation-booking')
    ->name('transportation-bookings.store');

// ── Journey bookings ────────────────────────────────────────────────────────
// A guest may ask what a journey costs and may ask for one. They cannot
// confirm, re-price or cancel it: each of those is a conversation the team
// records. The quote endpoint creates nothing and reserves nothing — there
// is no departure inventory — so it is a read with a body.
Route::post('journeys/{slug}/price-quote', [JourneyBookingController::class, 'quote'])
    ->middleware('throttle:journey-booking')
    ->name('journeys.price-quote');
Route::post('journey-bookings', [JourneyBookingController::class, 'store'])
    ->middleware('throttle:journey-booking')
    ->name('journey-bookings.store');

// ── Customer reviews ────────────────────────────────────────────────────────
// Opened with the booking's review token and nothing else: no account, no
// login. Every failure answers alike, so the endpoint cannot be used to
// discover which bookings exist.
Route::get('journey-reviews/{token}', [JourneyReviewController::class, 'show'])
    ->middleware('throttle:journey-review')
    ->name('journey-reviews.show');
Route::post('journey-reviews/{token}', [JourneyReviewController::class, 'store'])
    ->middleware('throttle:journey-review')
    ->name('journey-reviews.store');
// The booking's own photographs, for the holder of its review link.
Route::get('journey-reviews/{token}/photos/{media}', [JourneyPhotoController::class, 'forReview'])
    ->middleware('throttle:journey-review')
    ->name('journey-reviews.photo');
// A photograph a moderator approved for public display on a published
// review. Everything else on the private disk stays unreachable.
Route::get('journey-review-photos/{media}', [JourneyPhotoController::class, 'published'])
    ->name('journey-review-photos.show');
