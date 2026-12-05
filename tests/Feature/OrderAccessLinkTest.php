<?php

namespace Tests\Feature;

use App\Mail\ReadyForDispatchMail;
use App\Models\OrderAccessLink;
use App\Models\OrderModel;
use App\Models\User;
use App\services\OrderAccessService;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CheckoutSchema;
use Tests\TestCase;

class OrderAccessLinkTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CheckoutSchema::build();
        config(['app.frontend_url' => 'https://haneri.com']);
    }

    public function test_ready_for_dispatch_mail_uses_a_magic_order_link(): void
    {
        $user = $this->customer();
        $order = $this->order($user);

        $mail = new ReadyForDispatchMail($user, $order, 'delhivery', [
            ['awb' => '36348510000641', 'url' => 'https://www.delhivery.com/track-v2/package/36348510000641'],
        ]);

        $this->assertStringStartsWith('https://haneri.com/orders/access?token=', $mail->orderUrl);
        $this->assertSame(1, OrderAccessLink::count());
        $this->assertSame($user->id, OrderAccessLink::first()->user_id);
        $this->assertSame($order->id, OrderAccessLink::first()->order_id);
    }

    public function test_redeeming_a_valid_token_signs_the_customer_in(): void
    {
        $user = $this->customer();
        $order = $this->order($user);
        $url = app(OrderAccessService::class)->urlFor($user, $order);
        $token = parse_url($url, PHP_URL_QUERY);
        parse_str((string) $token, $query);

        $response = $this->postJson('/api/orders/access', ['token' => $query['token']]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.order_id', $order->id)
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonStructure(['data' => ['token', 'order_id', 'user']]);
    }

    public function test_expired_and_unknown_tokens_are_rejected(): void
    {
        $user = $this->customer();
        $order = $this->order($user);
        $link = OrderAccessLink::create([
            'token' => 'expired-token-abcdefghij',
            'user_id' => $user->id,
            'order_id' => $order->id,
            'expires_at' => now()->subMinute(),
        ]);

        $this->postJson('/api/orders/access', ['token' => $link->token])
            ->assertStatus(410);

        $this->postJson('/api/orders/access', ['token' => 'does-not-exist'])
            ->assertNotFound();
    }

    private function customer(): User
    {
        return User::create([
            'name' => 'Roman Dsouza',
            'email' => 'roman@example.com',
            'password' => Hash::make('secret'),
            'mobile' => '9876543210',
            'role' => 'customer',
        ]);
    }

    private function order(User $user): OrderModel
    {
        return OrderModel::create([
            'user_id' => $user->id,
            'total_amount' => 16990,
            'status' => 'processing',
            'payment_status' => 'paid',
            'shipping_address' => 'Mumbai',
            'shipping_charge' => '0',
        ]);
    }
}
