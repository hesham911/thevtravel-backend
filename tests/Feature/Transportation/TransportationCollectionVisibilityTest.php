<?php

namespace Tests\Feature\Transportation;

use App\Filament\Resources\TransportationBookingResource\Pages\ListTransportationBookings;
use App\Filament\Resources\TransportationBookingResource\Pages\ViewTransportationBooking;
use App\Models\Driver;
use App\Models\TransportationBooking;
use App\Models\TransportationCollectionRefund;
use App\Models\TransportationCustomerCollection;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Transportation\Concerns\RecordsTransportationFinance;
use Tests\TestCase;

class TransportationCollectionVisibilityTest extends TestCase
{
    use RecordsTransportationFinance, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_booking_viewers_cannot_read_collection_or_refund_details(): void
    {
        $booking = $this->bookingWithCollectionAndRefund();
        $this->actingAs($this->adminWith('transportation_bookings.view'), 'admin');

        Livewire::test(ViewTransportationBooking::class, ['record' => $booking->getKey()])
            ->assertOk()
            ->assertDontSee('Collection audit note')
            ->assertDontSee('$23.00');

        Livewire::test(ListTransportationBookings::class)
            ->assertOk()
            ->assertTableColumnHidden('collection_status');
    }

    public function test_collection_viewers_can_read_collection_and_refund_details(): void
    {
        $booking = $this->bookingWithCollectionAndRefund();
        $this->actingAs($this->adminWith('transportation_bookings.view', 'transportation_collections.view'), 'admin');

        Livewire::test(ViewTransportationBooking::class, ['record' => $booking->getKey()])
            ->assertOk()
            ->assertSee('Collection audit note')
            ->assertSee('$23.00');

        Livewire::test(ListTransportationBookings::class)
            ->assertOk()
            ->assertTableColumnVisible('collection_status');
    }

    private function bookingWithCollectionAndRefund(): TransportationBooking
    {
        $booking = TransportationBooking::factory()->confirmed()->create(['confirmed_price_usd' => '100.00', 'driver_id' => Driver::factory()]);
        $collection = TransportationCustomerCollection::factory()->forBooking($booking)->create(['notes' => 'Collection audit note']);
        TransportationCollectionRefund::factory()->forCollection($collection)->create(['amount_usd' => '23.00']);

        return $booking;
    }
}
