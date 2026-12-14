<?php

namespace Tests\Feature;

use App\Models\BusinessOrder;
use App\Models\Household;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

class BusinessOrderPaymentDateTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        $this->household = $this->makeHousehold();
        Sanctum::actingAs($this->makeUser($this->household));
    }

    private function makeOrder(array $overrides = []): BusinessOrder
    {
        return BusinessOrder::create(array_merge([
            'household_id' => $this->household->id,
            'date' => '2026-12-01',
            'paid_date' => '2026-12-11',
            'state' => 'RENDBEN',
            'order_status' => 'Teljesítve',
            'customer_name' => 'Teszt Vásárló',
            'channel' => 'Webshop',
            'payment_method' => 'Kártya',
            'provider' => 'Nincs',
            'destination' => 'Szolgáltatónál parkol',
            'amount' => 10000,
        ], $overrides));
    }

    public function test_explicit_null_paid_date_clears_the_payment_date_and_unpaid_state_is_saved(): void
    {
        $order = $this->makeOrder();

        $this->putJson("/api/business-orders/{$order->id}", [
            'paidDate' => null,
            'state' => 'KINT',
        ])
            ->assertOk()
            ->assertJsonPath('paidDate', null)
            ->assertJsonPath('state', 'KINT');

        $this->assertDatabaseHas('business_orders', [
            'id' => $order->id,
            'paid_date' => null,
            'state' => 'KINT',
        ]);
    }

    public function test_clearing_paid_date_without_state_derives_unpaid_state(): void
    {
        $order = $this->makeOrder();

        $this->putJson("/api/business-orders/{$order->id}", ['paidDate' => null])
            ->assertOk()
            ->assertJsonPath('paidDate', null)
            ->assertJsonPath('state', 'KINT');
    }

    public function test_clearing_paid_date_preserves_parked_state(): void
    {
        $order = $this->makeOrder(['state' => 'KINT_PARKOL']);

        $this->putJson("/api/business-orders/{$order->id}", ['paidDate' => null])
            ->assertOk()
            ->assertJsonPath('paidDate', null)
            ->assertJsonPath('state', 'KINT_PARKOL');

        $this->assertDatabaseHas('business_orders', [
            'id' => $order->id,
            'paid_date' => null,
            'state' => 'KINT_PARKOL',
        ]);
    }

    public function test_omitting_paid_date_in_partial_update_preserves_it(): void
    {
        $order = $this->makeOrder();

        $this->putJson("/api/business-orders/{$order->id}", [
            'orderStatus' => 'Feldolgozás alatt',
        ])
            ->assertOk()
            ->assertJsonPath('paidDate', '2026-12-11')
            ->assertJsonPath('state', 'RENDBEN')
            ->assertJsonPath('orderStatus', 'Feldolgozás alatt');
    }

    public function test_setting_paid_date_forces_paid_state(): void
    {
        $order = $this->makeOrder([
            'paid_date' => null,
            'state' => 'KINT_PARKOL',
        ]);

        $this->putJson("/api/business-orders/{$order->id}", [
            'paidDate' => '2026-12-14',
            'state' => 'KINT',
        ])
            ->assertOk()
            ->assertJsonPath('paidDate', '2026-12-14')
            ->assertJsonPath('state', 'RENDBEN');
    }

    public function test_moving_state_back_to_unpaid_clears_existing_paid_date(): void
    {
        $order = $this->makeOrder();

        $this->putJson("/api/business-orders/{$order->id}", ['state' => 'KINT'])
            ->assertOk()
            ->assertJsonPath('paidDate', null)
            ->assertJsonPath('state', 'KINT');
    }
}
