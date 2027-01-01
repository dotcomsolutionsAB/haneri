<?php

namespace Tests\Feature;

use App\Mail\ShipmentMilestoneMail;
use App\Models\OrderModel;
use App\Models\OrderShipment;
use App\Models\User;
use App\services\DelhiveryService;
use App\services\InstallationSupportService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\CheckoutSchema;
use Tests\TestCase;

class ShipmentSyncNoNotifyTest extends TestCase
{
    private const AWB = '36348510000265';

    protected function setUp(): void
    {
        parent::setUp();
        CheckoutSchema::build();
        Mail::fake();
        Http::fake();
    }

    public function test_normal_sync_messages_the_customer(): void
    {
        $this->shipment();
        $this->carrierReports('Delivered', 'DL');

        $this->artisan('shipments:sync-status')->assertSuccessful();

        Mail::assertSent(ShipmentMilestoneMail::class, 1);
    }

    public function test_no_notify_marks_delivered_without_any_message(): void
    {
        $shipment = $this->shipment();
        $this->carrierReports('Delivered', 'DL', now()->subHours(6)->toIso8601String());

        $this->artisan('shipments:sync-status', ['--no-notify' => true])->assertSuccessful();

        $this->assertSame('delivered', $shipment->fresh()->status);
        $this->assertSame('completed', OrderModel::find($shipment->order_id)->status);
        $this->assertSame(0, app(InstallationSupportService::class)->sendDue());
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_later_milestones_still_message_after_a_no_notify_sync(): void
    {
        $shipment = $this->shipment();
        $this->carrierReports('In Transit', 'UD');
        $this->artisan('shipments:sync-status', ['--no-notify' => true])->assertSuccessful();
        $this->artisan('shipments:sync-status')->assertSuccessful();

        $this->assertSame('in_transit', $shipment->fresh()->status);
        Mail::assertNothingSent();

        $this->carrierReports('Delivered', 'DL');
        $this->artisan('shipments:sync-status')->assertSuccessful();
        Mail::assertSent(ShipmentMilestoneMail::class, 1);
    }

    private function carrierReports(string $status, string $type, ?string $at = null): void
    {
        $this->mock(DelhiveryService::class)
            ->shouldReceive('trackShipments')
            ->andReturn(['ShipmentData' => [['Shipment' => [
                'AWB' => self::AWB,
                'Status' => ['Status' => $status, 'StatusType' => $type, 'StatusDateTime' => $at],
            ]]]]);
    }

    private function shipment(): OrderShipment
    {
        $user = User::create([
            'name' => 'Nilesh Dere',
            'email' => 'nilesh@example.com',
            'password' => 'secret-pass-123',
            'role' => 'customer',
        ]);
        $order = OrderModel::create([
            'user_id' => $user->id,
            'total_amount' => 16990,
            'status' => 'processing',
            'payment_status' => 'paid',
            'delivery_status' => 'pending',
            'shipping_address' => 'Raigad',
            'shipping_charge' => '0',
        ]);

        // An already-notified booking: these do message on a late "Delivered" scan.
        return OrderShipment::withoutEvents(fn () => OrderShipment::create([
            'order_id' => $order->id,
            'user_id' => $user->id,
            'courier' => 'delhivery',
            'status' => 'booked',
            'customer_name' => $user->name,
            'customer_email' => $user->email,
            'customer_phone' => '9876543210',
            'shipping_address' => 'Raigad',
            'awb_no' => self::AWB,
            'booked_at' => now()->subWeeks(8),
            'milestones_sent' => ['ready_for_dispatch'],
        ]));
    }
}
