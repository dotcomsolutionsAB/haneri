<?php

namespace Tests\Feature;

use App\Mail\OrderRefundedMail;
use App\Models\OrderModel;
use App\Models\PaymentModel;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\CheckoutSchema;
use Tests\TestCase;

class RazorpayRefundWebhookTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CheckoutSchema::build();
        config([
            'services.whatsapp.token' => 'test-token',
            'services.whatsapp.business_account_id' => '1271818951690161',
            'services.whatsapp.phone_number_id' => '1196510793549419',
            'services.whatsapp.api_version' => 'v22.0',
        ]);
        \Illuminate\Support\Facades\Cache::flush();
        Mail::fake();
        Http::fake([
            'graph.facebook.com/*/messages' => Http::response(['messages' => [['id' => 'wamid.1']]], 200),
            'graph.facebook.com/*message_templates*' => Http::response([
                'data' => [['name' => 'haneri_refund_processed_v2', 'status' => 'APPROVED']],
            ]),
        ]);
    }

    public function test_refund_processed_records_the_refund_and_notifies_once(): void
    {
        [$user, $order] = $this->paidOrder();

        $this->postWebhook($this->refundEvent('rfnd_ABC', 'pay_ABC', 1699000))->assertOk();
        // Razorpay can redeliver the same webhook.
        $this->postWebhook($this->refundEvent('rfnd_ABC', 'pay_ABC', 1699000))->assertOk();

        $fresh = $order->fresh();
        $this->assertSame('refunded', $fresh->payment_status);
        $this->assertSame('rfnd_ABC', $fresh->razorpay_refund_id);
        $this->assertSame('16990.00', (string) $fresh->refund_amount);
        $this->assertNotNull($fresh->refunded_at);
        $this->assertSame('refunded', PaymentModel::where('order_id', $order->id)->first()->status);

        Mail::assertSent(OrderRefundedMail::class, 1);
        Mail::assertSent(OrderRefundedMail::class, function (OrderRefundedMail $mail) use ($user) {
            return $mail->hasTo($user->email)
                && $mail->subjectLine() === 'Your Haneri refund has been processed'
                && $mail->refundAmount === 16990.0
                && $mail->refundReference === 'rfnd_ABC';
        });

        $sent = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), '/messages')
                && ($pair[0]['template']['name'] ?? null) === 'haneri_refund_processed_v2');
        $this->assertCount(1, $sent);
        $button = $sent->first()[0]['template']['components'][1]['parameters'][0]['text'] ?? null;
        $this->assertNotEmpty($button);
        $this->assertNotSame((string) $order->id, $button);
    }

    public function test_refund_for_an_unknown_payment_is_ignored(): void
    {
        Mail::fake();

        $this->postWebhook($this->refundEvent('rfnd_X', 'pay_UNKNOWN', 100))->assertOk();

        Mail::assertNothingSent();
    }

    /**
     * @return array{0: User, 1: OrderModel}
     */
    private function paidOrder(): array
    {
        $user = User::create([
            'name' => 'Refund Customer',
            'email' => 'refund@example.com',
            'mobile' => '9988776655',
            'password' => 'secret-pass-123',
            'role' => 'customer',
        ]);

        $order = OrderModel::create([
            'user_id' => $user->id,
            'total_amount' => 16990,
            'status' => 'cancelled',
            'payment_status' => 'paid',
            'delivery_status' => 'pending',
            'shipping_address' => 'Raigad',
            'shipping_charge' => '0',
            'razorpay_order_id' => 'order_ABC',
        ]);

        PaymentModel::create([
            'method' => 'upi',
            'razorpay_payment_id' => 'pay_ABC',
            'amount' => 16990,
            'status' => 'paid',
            'order_id' => $order->id,
            'razorpay_order_id' => 'order_ABC',
            'user' => $user->id,
        ]);

        return [$user, $order];
    }

    private function refundEvent(string $refundId, string $paymentId, int $paise): array
    {
        return [
            'event' => 'refund.processed',
            'payload' => ['refund' => ['entity' => [
                'id' => $refundId,
                'payment_id' => $paymentId,
                'amount' => $paise,
                'status' => 'processed',
            ]]],
        ];
    }

    private function postWebhook(array $payload)
    {
        config(['services.razorpay.webhook_secret' => 'hook-secret']);
        $body = json_encode($payload);

        return $this->call('POST', '/api/razorpay/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, 'hook-secret'),
        ], $body);
    }
}
