<?php

namespace Tests\Feature;

use App\Models\OrderModel;
use App\Models\OrderShipment;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CheckoutSchema;
use Tests\TestCase;

class TrackingRedirectTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CheckoutSchema::build();
    }

    public function test_delhivery_awb_resolves_to_delhivery_tracking_url(): void
    {
        $this->shipment('delhivery', '36348510000475');

        $this->getJson('/api/track/36348510000475')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.url', 'https://www.delhivery.com/track-v2/package/36348510000475');
    }

    public function test_shiprocket_awb_resolves_to_shiprocket_tracking_url(): void
    {
        $this->shipment('shiprocket', 'SR123456789');

        $this->getJson('/api/track/SR123456789')
            ->assertOk()
            ->assertJsonPath('data.url', 'https://shiprocket.co/tracking/SR123456789');
    }

    public function test_unknown_awb_returns_not_found(): void
    {
        $this->getJson('/api/track/DOESNOTEXIST')
            ->assertNotFound();
    }

    private function shipment(string $courier, string $awb): void
    {
        $user = User::create([
            'name' => 'Track User',
            'email' => 'track-'.uniqid().'@example.com',
            'password' => Hash::make('secret'),
            'mobile' => '9876500001',
            'role' => 'customer',
        ]);
        $order = OrderModel::create([
            'user_id' => $user->id,
            'total_amount' => 1000,
            'status' => 'dispatched',
            'payment_status' => 'paid',
            'shipping_address' => 'Mumbai',
            'shipping_charge' => '0',
        ]);
        OrderShipment::withoutEvents(fn () => OrderShipment::create([
            'order_id' => $order->id,
            'user_id' => $user->id,
            'courier' => $courier,
            'status' => 'in_transit',
            'awb_no' => $awb,
            'customer_name' => $user->name,
            'customer_phone' => $user->mobile,
            'customer_email' => $user->email,
            'milestones_sent' => ['dispatched'],
        ]));
    }
}
