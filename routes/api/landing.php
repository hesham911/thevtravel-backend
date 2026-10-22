<?php

use App\Http\Controllers\Api\Public\Landing\AboutUsController;
use App\Http\Controllers\Api\Public\Landing\BookingController;
use App\Http\Controllers\Api\Public\Landing\ContactUsController;
use App\Http\Controllers\Api\Public\Landing\HomeController;
use App\Http\Controllers\Api\Public\Landing\NewsletterController;
use App\Http\Controllers\Api\Public\Landing\PortfolioController;
use App\Http\Controllers\Api\Public\Landing\PrivacyPolicyController;
use App\Http\Controllers\Api\Public\Landing\SiteSettingsController;
use App\Http\Controllers\Api\Public\Landing\TermsController;
use Illuminate\Support\Facades\Route;

Route::get('/ping', fn () => response()->json(['message' => 'pong']))->name('ping');

// ── Site-wide settings (logo, copyright, social links) ──────────────────────
Route::get('settings', SiteSettingsController::class)->name('settings');

// ── Home ───────────────────────────────────────────────────────────────────
Route::get('home', HomeController::class)->name('home');
Route::post('newsletter/subscribe', [NewsletterController::class, 'subscribe'])
    ->middleware('throttle:landing-forms')
    ->name('newsletter.subscribe');

// ── Future-Ready Insights (company portfolio by email) ─────────────────────
Route::post('portfolio-request', [PortfolioController::class, 'store'])
    ->middleware('throttle:landing-forms')
    ->name('portfolio-request');

// ── About Us ───────────────────────────────────────────────────────────────
Route::get('about-us', AboutUsController::class)->name('about-us');

// ── Contact Us ─────────────────────────────────────────────────────────────
Route::get('contact', [ContactUsController::class, 'show'])->name('contact.show');
Route::post('contact', [ContactUsController::class, 'store'])
    ->middleware('throttle:landing-forms')
    ->name('contact.store');

// ── Booking Call ───────────────────────────────────────────────────────────
Route::get('booking/availability', [BookingController::class, 'availability'])->name('booking.availability');
Route::post('booking', [BookingController::class, 'store'])
    ->middleware('throttle:landing-forms')
    ->name('booking.store');

// ── Privacy Policy & Terms ─────────────────────────────────────────────────
Route::get('privacy-policy', PrivacyPolicyController::class)->name('privacy-policy');
Route::get('terms-and-conditions', TermsController::class)->name('terms-and-conditions');
