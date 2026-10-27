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
Route::get('blog-categories', [BlogController::class, 'categories'])->name('blog-categories.index');
Route::get('blogs', [BlogController::class, 'index'])->name('blogs.index');
Route::get('blogs/{slug}', [BlogController::class, 'show'])->name('blogs.show');
Route::get('faq-categories', [FaqController::class, 'categories'])->name('faq-categories.index');
Route::get('faqs', [FaqController::class, 'index'])->name('faqs.index');
Route::get('settings', [SettingsController::class, 'index'])->name('settings.index');
Route::get('marketing/analytics', [AnalyticsController::class, 'index'])->name('marketing.analytics.index');
Route::get('marketing/pixels', [MarketingPixelController::class, 'index'])->name('marketing.pixels.index');
Route::post('contact', [ContactController::class, 'store'])->name('contact.store');
// ── Transportation ──────────────────────────────────────────────────────────
// Guests ask for a car here and get a reference back. There is deliberately
// no public endpoint for changing, confirming or cancelling a request: each
// of those is a conversation with the dispatcher, recorded in the dashboard
// by whoever had it.
Route::post('transportation-bookings', [TransportationBookingController::class, 'store'])
    ->middleware('throttle:transportation-booking')
    ->name('transportation-bookings.store');
