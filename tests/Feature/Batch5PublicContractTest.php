<?php

namespace Tests\Feature;

use App\Models\Journey;
use App\Models\JourneyBooking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

class Batch5PublicContractTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    public function test_public_catalogue_detail_quote_and_acknowledgement_exclude_internal_financial_state(): void
    {
        $journey = $this->publishedJourney();
        Journey::factory()->draft()->create(['slug' => 'batch5-private-draft']);
        $catalogue = $this->getJson('/api/public/journeys')->assertOk()->assertJsonCount(1, 'data');
        $detail = $this->getJson('/api/public/journeys/'.$journey->slug)->assertOk();
        $this->getJson('/api/public/journeys/batch5-private-draft')->assertNotFound();
        $party = ['journey_id' => $journey->id, 'booking_type' => 'group', 'travel_date' => now()->addDays(7)->toDateString(), 'adults_count' => 4];
        $quote = $this->postJson('/api/public/journeys/'.$journey->slug.'/price-quote', $party)->assertOk()
            ->assertJsonPath('data.currency', 'USD')->assertJsonPath('data.total', '600.00');
        $acknowledgement = $this->postJson('/api/public/journey-bookings', [
            ...$party, 'quote_token' => $quote->json('data.quote_token'), 'full_name' => 'TEST ONLY Batch 5 API',
            'phone_country_code' => '+20', 'phone_number' => '1012345678',
            'final_price_amount' => '0.01', 'status' => 'completed', 'driver_id' => 999,
        ])->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.price.calculated_total', '600.00');
        foreach ([$catalogue, $detail, $quote, $acknowledgement] as $response) {
            $this->assertNoInternalFinancialKeys($response->json());
        }
        $stored = JourneyBooking::where('reference', $acknowledgement->json('data.reference'))->sole();
        $this->assertNull($stored->final_price_amount);
        $this->assertNull($stored->journey_departure_id);
        $this->assertSame('pending', $stored->status->value);
        $this->assertSame('600.00', $stored->original_price_amount);
    }

    #[TestWith([13])]
    #[TestWith([16])]
    #[TestWith([17])]
    #[TestWith([255])]
    public function test_public_price_on_request_storage_is_distinct_from_operational_and_automatic_limits(int $travelers): void
    {
        $journey = $this->journeyWithMinibus();
        $party = ['journey_id' => $journey->id, 'booking_type' => 'group', 'travel_date' => now()->addDays(7)->toDateString(), 'adults_count' => $travelers];
        $quote = $this->postJson('/api/public/journeys/'.$journey->slug.'/price-quote', $party)->assertOk()
            ->assertJsonPath('data.total', null)->assertJsonPath('data.price_on_request', true);
        $acknowledgement = $this->postJson('/api/public/journey-bookings', [
            ...$party, 'quote_token' => $quote->json('data.quote_token'), 'full_name' => 'TEST ONLY Batch 5 large party',
            'phone_country_code' => '+20', 'phone_number' => '1012345678',
        ])->assertCreated()->assertJsonPath('data.price.calculated_total', null)->assertJsonPath('data.price.price_on_request', true);
        $stored = JourneyBooking::where('reference', $acknowledgement->json('data.reference'))->sole();
        $this->assertSame($travelers, $stored->total_travellers);
        $this->assertNull($stored->original_price_amount);
        $this->assertNull($stored->journey_departure_id);
    }

    /** @param array<array-key, mixed> $payload */
    private function assertNoInternalFinancialKeys(array $payload): void
    {
        $confidential = ['cost_model', 'operating_cost_egp', 'operating_cost_usd', 'cost_egp', 'cost_usd', 'profit', 'estimated_profit_usd',
            'markup', 'markup_percentage', 'egp_per_usd', 'egp_per_usd_used', 'reporting_egp_per_usd', 'estimate_snapshot',
            'agreed_transportation_fee_egp', 'agreed_guide_fee_egp', 'company_receivable', 'admin_notes', 'review_token', 'driver_id', 'tour_guide_id'];
        $this->assertSame([], array_values(array_intersect(array_keys($payload), $confidential)));
        foreach ($payload as $value) {
            if (is_array($value)) {
                $this->assertNoInternalFinancialKeys($value);
            }
        }
    }
}
