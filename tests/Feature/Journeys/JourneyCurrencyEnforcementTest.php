<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\CreateJourneyBooking;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Filament\Resources\JourneyResource\Pages\EditJourney;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Services\Journeys\JourneyBookingPricing;
use App\Support\Transportation\Money;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * One currency, enforced by the backend rather than by a dropdown.
 *
 * The business prices, books, collects and settles in US dollars. A select
 * with one option is what an administrator sees; these tests are about what
 * happens when something other than that select does the asking.
 *
 * The second theme is what the application does with a row that already
 * holds another currency: it refuses to quote it and serves it as unpriced,
 * and it never rewrites the stored figure. Reading 3 200 of something else
 * as 3 200 dollars is the mistake these rules exist to prevent, and
 * "correcting" the code on the row would be exactly that mistake.
 */
class JourneyCurrencyEnforcementTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
    }

    public function test_a_journey_cannot_be_saved_with_another_currency(): void
    {
        $journey = $this->publishedJourney('3200.00');

        $this->expectException(DomainException::class);

        $journey->forceFill(['currency' => 'EUR'])->save();
    }

    public function test_the_guard_does_not_interfere_with_ordinary_edits(): void
    {
        $journey = $this->publishedJourney('3200.00');

        $journey->forceFill(['base_adult_price' => '3500.00'])->save();

        $this->assertSame('3500.00', $journey->fresh()->base_adult_price);
        $this->assertSame(Money::CURRENCY, $journey->fresh()->currency);
    }

    public function test_the_dashboard_refuses_a_currency_its_select_never_offered(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = $this->journeyAdmin(['content.view', 'content.update']);
        $this->actingAs($admin, 'admin');

        $journey = $this->publishedJourney('3200.00');

        // A crafted request, not a click: the form is told a currency the
        // dropdown does not contain.
        Livewire::test(EditJourney::class, ['record' => $journey->getKey()])
            ->fillForm(['currency' => 'EUR'])
            ->call('save')
            ->assertHasFormErrors(['currency']);

        $this->assertSame(Money::CURRENCY, $journey->fresh()->currency);
    }

    public function test_a_catalogue_price_in_another_currency_is_never_quoted(): void
    {
        $journey = $this->publishedJourney('3200.00');
        // Written straight to the database, the way a legacy row or an
        // import would have arrived — the model guard is not the subject
        // here, the refusal to read it as dollars is.
        Journey::query()->whereKey($journey->getKey())->update(['currency' => 'EUR']);
        $journey->refresh();

        $this->expectException(JourneyBookingException::class);

        app(JourneyBookingPricing::class)->quote($journey, now()->addDays(10)->toDateString(), adultsCount: 1);
    }

    public function test_such_a_journey_cannot_be_booked_by_a_guest_or_an_administrator(): void
    {
        $journey = $this->publishedJourney('3200.00');
        Journey::query()->whereKey($journey->getKey())->update(['currency' => 'EUR']);

        $payload = [
            'journey_id' => $journey->getKey(),
            'full_name' => 'Ada Lovelace',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'travel_date' => now()->addDays(10)->toDateString(),
            'booking_type' => 'private',
            'adults_count' => 1,
        ];

        // The public endpoint reports it as a rejected request, not a fault.
        $this->postJson('/api/public/journey-bookings', $payload)->assertStatus(422);

        // And an administrator is held to the same rule.
        try {
            app(CreateJourneyBooking::class)->handle($payload, $this->journeyAdmin());
            $this->fail('A journey priced in another currency was booked.');
        } catch (JourneyBookingException) {
            // Expected.
        }

        $this->assertSame(0, JourneyBooking::query()->count());
        // The stored figure is untouched: nothing here converts or corrects.
        $this->assertSame('3200.00', $journey->fresh()->base_adult_price);
        $this->assertSame('EUR', $journey->fresh()->currency);
    }

    public function test_such_a_journey_is_served_as_unpriced_rather_than_as_dollars(): void
    {
        $journey = $this->publishedJourney('3200.00');
        Journey::query()->whereKey($journey->getKey())->update(['currency' => 'EUR']);

        $response = $this->getJson('/api/public/journeys/'.$journey->slug);

        $response->assertOk()
            // "Price on request", never 3 200 with a dollar sign on it.
            ->assertJsonPath('data.price.amount', null);
    }

    public function test_every_journey_money_column_records_the_one_currency(): void
    {
        $journey = $this->publishedJourney('3200.00');

        $booking = app(CreateJourneyBooking::class)->handle([
            'journey_id' => $journey->getKey(),
            'full_name' => 'Ada Lovelace',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'travel_date' => now()->addDays(10)->toDateString(),
            'booking_type' => 'private',
            'adults_count' => 2,
            'children' => [['age' => 7]],
        ], $this->journeyAdmin());

        $this->assertSame(Money::CURRENCY, $booking->currency);
        $this->assertSame(Money::CURRENCY, $booking->original_price_breakdown['currency']);
        // The operating costs behind it are EGP and say so, and they never
        // reach a public payload — the two currencies are labelled, not
        // inferred.
        $this->assertSame('EGP', $booking->original_price_breakdown['cost_model']['costs_egp']['currency']);

        $quote = app(JourneyBookingPricing::class)
            ->quote($journey, now()->addDays(10)->toDateString(), adultsCount: 1);

        $this->assertArrayNotHasKey('costs_egp', $quote->toPublicArray());
        $this->assertArrayNotHasKey('markup_percentage', $quote->toPublicArray());
        $this->assertArrayNotHasKey('egp_per_usd', $quote->toPublicArray());

        $this->assertSame(Money::CURRENCY, $quote->currency);
        $this->assertSame(Money::CURRENCY, $quote->toPublicArray()['currency']);
    }

    public function test_the_public_quote_endpoint_answers_in_the_one_currency(): void
    {
        $journey = $this->publishedJourney('3200.00');

        $this->postJson("/api/public/journeys/{$journey->slug}/price-quote", [
            'travel_date' => now()->addDays(10)->toDateString(),
            'booking_type' => 'group',
            'adults_count' => 2,
            'children' => [['age' => 7], ['age' => 3]],
        ])
            ->assertOk()
            ->assertJsonPath('data.currency', Money::CURRENCY)
            // Four travellers, so $150 per adult: 2 adults, one half-price
            // child and one infant who travels free.
            ->assertJsonPath('data.total', '375.00')
            // The cost side never leaves the building.
            ->assertJsonMissingPath('data.costs_egp')
            ->assertJsonMissingPath('data.markup_percentage')
            ->assertJsonMissingPath('data.egp_per_usd');
    }

    /**
     * The currency guard still bites before the cost model is reached: a
     * journey whose selling currency is not USD is refused outright, however
     * well its operating costs are configured.
     */
    public function test_a_fully_costed_journey_in_another_currency_is_still_refused(): void
    {
        $journey = $this->publishedJourney('3200.00');
        Journey::query()->whereKey($journey->getKey())->update(['currency' => 'EUR']);

        $this->expectException(JourneyBookingException::class);

        app(JourneyBookingPricing::class)
            ->quote($journey->fresh(), now()->addDays(10)->toDateString(), adultsCount: 2);
    }
}
