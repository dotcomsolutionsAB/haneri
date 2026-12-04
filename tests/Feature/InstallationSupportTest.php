<?php

namespace Tests\Feature;

use App\Mail\InstallationSupportMail;
use App\Models\OrderModel;
use App\Models\OrderShipment;
use App\Models\User;
use App\services\InstallationSupportService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\CheckoutSchema;
use Tests\TestCase;

class InstallationSupportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CheckoutSchema::build();
        Mail::fake();
        Http::fake();
    }

    public function test_sends_once_five_hours_after_delivery(): void
    {
        $user = $this->customer();
        $order = $this->order($user->id);
        $shipment = $this->deliveredShipment($order, $user, now()->subHours(6));

        $this->assertSame(1, app(InstallationSupportService::class)->sendDue());
        $this->assertSame(0, app(InstallationSupportService::class)->sendDue());

        Mail::assertSent(InstallationSupportMail::class, 1);
        Mail::assertSent(InstallationSupportMail::class, function (InstallationSupportMail $mail) use ($user) {
            return $mail->hasTo($user->email) && $mail->productName === 'Haneri Air Fan';
        });
        $this->assertContains('installation', $shipment->fresh()->milestones_sent);
    }

    public function test_does_not_send_before_five_hours(): void
    {
        $user = $this->customer();
        $order = $this->order($user->id);
        $this->deliveredShipment($order, $user, now()->subHours(2));

        $this->assertSame(0, app(InstallationSupportService::class)->sendDue());
        Mail::assertNothingSent();
    }

    public function test_skips_old_deliveries_so_history_is_not_mailed(): void
    {
        $user = $this->customer();
        $order = $this->order($user->id);
        $this->deliveredShipment($order, $user, now()->subHours(30));

        $this->assertSame(0, app(InstallationSupportService::class)->sendDue());
        Mail::assertNothingSent();
    }

    public function test_skips_cancelled_or_refunded_orders(): void
    {
        $user = $this->customer();
        $order = $this->order($user->id, 'refunded');
        $this->deliveredShipment($order, $user, now()->subHours(6));

        $this->assertSame(0, app(InstallationSupportService::class)->sendDue());
        Mail::assertNothingSent();
    }

    private function customer(): User
    {
        return User::create([
            'name' => 'Nilesh Dere',
            'email' => 'nilesh@example.com',
            'password' => 'secret-pass-123',
            'role' => 'customer',
        ]);
    }

    private function order(int $userId, string $status = 'completed'): OrderModel
    {
        return OrderModel::create([
            'user_id' => $userId,
            'total_amount' => 16990,
            'status' => $status,
            'payment_status' => 'paid',
            'delivery_status' => 'completed',
            'shipping_address' => 'Raigad',
            'shipping_charge' => '0',
        ]);
    }

    private function deliveredShipment(OrderModel $order, User $user, $deliveredAt): OrderShipment
    {
        return OrderShipment::create([
            'order_id' => $order->id,
            'user_id' => $user->id,
            'courier' => 'Delhivery',
            'status' => 'delivered',
            'customer_name' => $user->name,
            'customer_email' => $user->email,
            'products_description' => 'Haneri Air Fan',
            'shipping_address' => 'Raigad',
            'awb_no' => '36348510000475',
            'booked_at' => $deliveredAt->copy()->subDays(2),
            'delivered_at' => $deliveredAt,
        ]);
    }
}
