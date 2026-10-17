<?php

namespace Tests\Feature\Auth\Admin;

use App\Contracts\PhoneVerificationProviderInterface;
use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Filament\Pages\Auth\EditProfile;
use App\Http\Middleware\SetAdminLocale;
use App\Livewire\AdminLocaleSwitcher;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The admin's chosen panel language has to outlive the session that set it.
 * That takes three cooperating pieces — a column to hold it, a switcher that
 * writes it, and middleware that reads it back — so they are covered together.
 */
class AdminLocalePreferenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // EditProfile resolves PhoneNumberService, which would otherwise try to
        // construct the real Twilio provider. No test here touches a phone.
        $this->mock(PhoneVerificationProviderInterface::class);
    }

    private function admin(array $attributes = []): Admin
    {
        return Admin::factory()->create(array_merge([
            'status' => AccountStatus::Active,
            'type' => AdminType::Admin,
            'password' => Hash::make('password'),
        ], $attributes));
    }

    /**
     * Drive the middleware directly. Building the request by hand is what lets
     * a single test state exactly one combination of (session, stored locale)
     * without a login flow quietly seeding either of them.
     */
    private function resolveLocaleFor(?Admin $admin, array $session): string
    {
        $request = Request::create('/admin');

        $request->setLaravelSession(app('session.store'));

        foreach ($session as $key => $value) {
            $request->session()->put($key, $value);
        }

        if ($admin !== null) {
            $request->setUserResolver(fn (?string $guard = null) => $guard === 'admin' ? $admin : null);
        }

        (new SetAdminLocale)->handle($request, fn () => new Response);

        return App::getLocale();
    }

    // ─── Schema ───────────────────────────────────────────────────────────────

    public function test_admins_table_has_a_locale_column(): void
    {
        $this->assertTrue(
            Schema::hasColumn('admins', 'locale'),
            'admins.locale is required to persist the panel language preference.'
        );
    }

    public function test_factory_creates_admin_with_a_supported_locale(): void
    {
        $this->assertContains(Admin::factory()->create()->locale, ['ar', 'en']);
    }

    // ─── Middleware precedence ────────────────────────────────────────────────

    public function test_session_locale_wins_over_stored_locale(): void
    {
        $admin = $this->admin(['locale' => 'ar']);

        $this->assertSame('en', $this->resolveLocaleFor($admin, ['admin_locale' => 'en']));
    }

    public function test_stored_locale_is_used_when_session_has_none(): void
    {
        $admin = $this->admin(['locale' => 'en']);

        $this->assertSame('en', $this->resolveLocaleFor($admin, []));
    }

    public function test_falls_back_to_default_when_no_session_and_no_admin(): void
    {
        $this->assertSame('ar', $this->resolveLocaleFor(null, []));
    }

    public function test_unsupported_stored_locale_falls_back_safely(): void
    {
        $admin = $this->admin();

        // Bypass the model so the column holds a value the app no longer ships,
        // which is exactly what retiring a locale would leave behind.
        Admin::withoutEvents(fn () => Admin::where('id', $admin->id)->update(['locale' => 'fr']));

        $this->assertSame('ar', $this->resolveLocaleFor($admin->fresh(), []));
    }

    public function test_unsupported_session_locale_falls_back_to_stored_locale(): void
    {
        $admin = $this->admin(['locale' => 'en']);

        $this->assertSame('en', $this->resolveLocaleFor($admin, ['admin_locale' => 'fr']));
    }

    /**
     * Reading the preference must never write it back — otherwise the first
     * page load of a session would pin the language and the switcher could
     * never move it afterwards.
     */
    public function test_reading_stored_locale_does_not_rewrite_it(): void
    {
        $admin = $this->admin(['locale' => 'en']);

        $this->resolveLocaleFor($admin, ['admin_locale' => 'ar']);

        $this->assertSame('en', $admin->fresh()->locale);
    }

    // ─── Switcher ─────────────────────────────────────────────────────────────

    public function test_switcher_persists_locale_to_the_authenticated_admin(): void
    {
        $admin = $this->admin(['locale' => 'ar']);

        Livewire::actingAs($admin, 'admin')
            ->test(AdminLocaleSwitcher::class)
            ->call('switchLocale', 'en');

        $this->assertSame('en', $admin->fresh()->locale);
        $this->assertSame('en', session('admin_locale'));
    }

    public function test_switcher_rejects_an_unsupported_locale(): void
    {
        $admin = $this->admin(['locale' => 'ar']);

        Livewire::actingAs($admin, 'admin')
            ->test(AdminLocaleSwitcher::class)
            ->call('switchLocale', 'fr');

        $this->assertSame('ar', $admin->fresh()->locale);
        $this->assertNull(session('admin_locale'));
    }

    public function test_switcher_does_not_fail_without_an_authenticated_admin(): void
    {
        Livewire::test(AdminLocaleSwitcher::class)
            ->call('switchLocale', 'en')
            ->assertOk();

        $this->assertSame('en', session('admin_locale'));
    }

    // ─── Profile field ────────────────────────────────────────────────────────

    public function test_admin_can_change_locale_from_the_profile_page(): void
    {
        $admin = $this->admin(['locale' => 'ar']);

        Livewire::actingAs($admin, 'admin')
            ->test(EditProfile::class)
            ->fillForm(['locale' => 'en'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('en', $admin->fresh()->locale);
    }

    public function test_profile_form_is_prefilled_with_the_stored_locale(): void
    {
        $admin = $this->admin(['locale' => 'en']);

        Livewire::actingAs($admin, 'admin')
            ->test(EditProfile::class)
            ->assertFormSet(['locale' => 'en']);
    }

    public function test_profile_rejects_an_unsupported_locale(): void
    {
        $admin = $this->admin(['locale' => 'ar']);

        Livewire::actingAs($admin, 'admin')
            ->test(EditProfile::class)
            ->fillForm(['locale' => 'fr'])
            ->call('save')
            ->assertHasFormErrors(['locale']);

        $this->assertSame('ar', $admin->fresh()->locale);
    }

    /**
     * The locale select is an addition to the profile form, not a replacement
     * for anything already on it.
     */
    public function test_existing_profile_fields_still_save(): void
    {
        $admin = $this->admin(['locale' => 'ar']);

        Livewire::actingAs($admin, 'admin')
            ->test(EditProfile::class)
            ->fillForm([
                'first_name' => 'Nour',
                'last_name' => 'Adel',
                'job_title' => 'Editor',
                'locale' => 'en',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $admin->refresh();

        $this->assertSame('Nour', $admin->first_name);
        $this->assertSame('Adel', $admin->last_name);
        $this->assertSame('Editor', $admin->job_title);
        $this->assertSame('en', $admin->locale);
    }
}
