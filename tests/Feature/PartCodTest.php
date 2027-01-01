<?php

namespace Tests\Feature;

use App\Http\Controllers\DelhiveryServiceController;
use App\Http\Controllers\RazorpayController;
use App\Http\Controllers\SettingController;
use App\Mail\OrderPlacedMail;
use App\Models\CartModel;
use App\Models\CouponModel;
use App\Models\OrderItemModel;
use App\Models\OrderModel;
use App\Models\OrderShipment;
use App\Models\PaymentModel;
use App\Models\ProductModel;
use App\Models\ProductVariantModel;
use App\Models\SettingModel;
use App\Models\User;
use App\services\DelhiveryService;
use App\services\PartCodService;
use App\services\ShiprocketBookingService;
use App\services\WhatsAppService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CheckoutSchema;
use Tests\TestCase;

class PartCodFakeRazorpay extends RazorpayController
{
    public static array $created = [];

    public function createOrder(Request $request)
    {
        $id = 'order_PC' . (count(self::$created) + 1);
        self::$created[] = ['id' => $id, 'amount' => $request->amount];

        return response()->json(['success' => true, 'order_id' => $id, 'order' => ['id' => $id]], 201);
    }
}

class PartCodFakeDelhivery extends DelhiveryService
{
    public array $response = [];
    public int $calls = 0;

    public function checkPincodeServiceability(string $pincode): array
    {
        $this->calls++;

        return $this->response;
    }
}

class PartCodTest extends TestCase
{
    private const SECRET = 'test_secret_value';
    private const ADDRESS = 'Ramesh Kumar, 9876543210, Mumbai, Maharashtra, India, 400001, 12 MG Road';

    private PartCodFakeDelhivery $delhivery;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
            'services.razorpay.key' => 'rzp_test_KEY',
            'services.razorpay.secret' => self::SECRET,
            'services.razorpay.webhook_secret' => 'hook-secret',
        ]);
        CheckoutSchema::build();
        Cache::flush();
        Mail::fake();
        Http::fake();

        PartCodFakeRazorpay::$created = [];
        $this->app->bind(RazorpayController::class, fn () => new PartCodFakeRazorpay());
        $this->delhivery = new PartCodFakeDelhivery();
        $this->delhivery->response = $this->pincode('Y');
        $this->app->instance(DelhiveryService::class, $this->delhivery);

        $this->enable();
    }

    private function pincode(string $cod, string $remarks = ''): array
    {
        return ['delivery_codes' => [['postal_code' => ['pin' => 400001, 'cod' => $cod, 'pre_paid' => 'Y', 'remarks' => $remarks]]]];
    }

    private function enable(array $extra = []): void
    {
        SettingModel::updateOrCreate(['key' => SettingController::PART_COD_KEY], ['value' => json_encode(array_merge([
            'enabled' => true, 'advance_percent' => 20, 'min_order' => null, 'max_order' => null,
        ], $extra))]);
    }

    private function user(string $role = 'customer'): User
    {
        static $n = 0;
        $n++;

        return User::create([
            'name' => 'User ' . $n, 'email' => "pc{$n}@example.com", 'password' => 'secret-pass-123',
            'mobile' => '8' . str_pad((string) $n, 9, '0', STR_PAD_LEFT), 'role' => $role,
        ]);
    }

    /** MRP 16,990 at the usual 50% off = 8,495 */
    private function customerWithCart(int $isCod = 1, int $qty = 1, float $mrp = 16990): User
    {
        $user = $this->user();
        $product = ProductModel::create(['name' => 'Fan', 'slug' => 'fan-' . uniqid(), 'is_ecommerce' => true]);
        $variant = ProductVariantModel::create([
            'product_id' => $product->id, 'variant_value' => 'Matte Black',
            'regular_price' => $mrp, 'customer_discount' => 50, 'is_cod' => $isCod,
        ]);
        CartModel::create(['user_id' => (string) $user->id, 'product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => $qty]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function place(array $extra = [])
    {
        return $this->postJson('/api/orders', array_merge([
            'status' => 'pending', 'payment_status' => 'pending',
            'shipping_address' => self::ADDRESS, 'shipping_charge' => 0, 'payment_mode' => 'part_cod',
        ], $extra));
    }

    private function payAdvance(OrderModel $order, string $paymentId = 'pay_ADV')
    {
        return $this->postJson("/api/orders/{$order->id}/verify-payment", [
            'razorpay_order_id' => $order->razorpay_order_id,
            'razorpay_payment_id' => $paymentId,
            'razorpay_signature' => hash_hmac('sha256', $order->razorpay_order_id . '|' . $paymentId, self::SECRET),
        ]);
    }

    private function webhook(string $event, OrderModel $order, string $paymentId = 'pay_ADV')
    {
        $body = json_encode(['event' => $event, 'payload' => ['payment' => ['entity' => [
            'id' => $paymentId, 'order_id' => $order->razorpay_order_id, 'method' => 'upi',
        ]]]]);

        return $this->call('POST', '/api/razorpay/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, 'hook-secret'),
        ], $body);
    }

    private function paidAdvanceOrder(): OrderModel
    {
        $this->customerWithCart();
        $this->place()->assertStatus(201);
        $order = OrderModel::latest('id')->first();
        $this->payAdvance($order)->assertOk();

        return $order->refresh();
    }

    // ── amounts and eligibility ──────────────────────────────────────────

    public function test_split_always_adds_up_and_keeps_the_balance_in_whole_rupees(): void
    {
        $this->assertSame(['advance' => 1699.0, 'balance' => 6796.0], PartCodService::split(8495, 20));
        foreach ([[5995.29, 20], [999.99, 33], [12345.67, 1], [8070.25, 99]] as [$total, $percent]) {
            $split = PartCodService::split($total, $percent);
            $this->assertSame($total, round($split['advance'] + $split['balance'], 2));
            $this->assertSame(floor($split['balance']), $split['balance']);
        }
    }

    public function test_only_the_advance_on_the_discounted_price_is_charged_online(): void
    {
        $user = $this->customerWithCart();
        $res = $this->place();

        $res->assertStatus(201);
        $this->assertSame(169900, PartCodFakeRazorpay::$created[0]['amount']);
        $this->assertSame(169900, $res->json('data.data.razorpay_amount'));

        $order = OrderModel::first();
        $this->assertEquals(8495, $order->total_amount);
        $this->assertEquals(1699, $order->advance_amount);
        $this->assertEquals(6796, $order->balance_amount);
        $this->assertSame('pending', $order->payment_status);
        $this->assertEquals(1699, PaymentModel::first()->amount);
        $this->assertEquals(6796, OrderShipment::first()->cod_amount);
        $this->assertSame(1, CartModel::where('user_id', (string) $user->id)->count(), 'cart stays until the advance is paid');
    }

    public function test_payment_options_match_what_the_order_charges_with_a_coupon(): void
    {
        $this->customerWithCart();
        CouponModel::create([
            'coupon_code' => 'SAVE5', 'discount_type' => 'percentage', 'discount_value' => 5,
            'status' => 'active', 'count' => 5, 'validity' => now()->addDay()->toDateString(),
        ]);

        $options = $this->postJson('/api/orders/payment-options', ['pincode' => '400001', 'coupon_code' => 'SAVE5'])
            ->assertOk()->assertJsonPath('data.part_cod.available', true);
        $this->place(['coupon_code' => 'SAVE5'])->assertStatus(201);

        $order = OrderModel::first();
        $this->assertEquals(8070.25, $order->total_amount);
        $this->assertEquals($order->total_amount, $options->json('data.total_amount'));
        $this->assertEquals($order->advance_amount, $options->json('data.part_cod.pay_now'));
        $this->assertEquals($order->balance_amount, $options->json('data.part_cod.pay_on_delivery'));
    }

    public function test_part_cod_is_refused_when_a_rule_is_not_met(): void
    {
        $this->customerWithCart();

        $this->enable(['enabled' => false]);
        $this->place()->assertStatus(422);
        $this->postJson('/api/orders/payment-options', ['pincode' => '400001'])
            ->assertOk()->assertJsonPath('data.part_cod.enabled', false);

        $this->enable(['min_order' => 9000]);
        $this->place()->assertStatus(422);
        $this->enable(['max_order' => 8000]);
        $this->place()->assertStatus(422);

        $this->enable();
        $this->customerWithCart(isCod: 0);
        $this->place()->assertStatus(422);

        $this->assertSame(0, OrderModel::count());
    }

    public function test_pincode_must_be_confirmed_by_delhivery(): void
    {
        $this->customerWithCart();

        foreach ([$this->pincode('N'), $this->pincode('Y', 'Embargo'), ['delivery_codes' => []], ['error' => 'timeout']] as $response) {
            Cache::flush();
            $this->delhivery->response = $response;
            $this->place()->assertStatus(422);
        }
        $this->assertSame(0, OrderModel::count());

        // a failed check is not remembered, a real answer is
        $this->delhivery->response = $this->pincode('Y');
        $this->delhivery->calls = 0;
        $this->place()->assertStatus(201);
        $this->postJson('/api/orders/payment-options', ['pincode' => '400001'])->assertJsonPath('data.part_cod.available', true);
        $this->assertSame(1, $this->delhivery->calls);
    }

    public function test_customers_cannot_place_full_cod_orders(): void
    {
        $this->customerWithCart();
        $this->place(['payment_mode' => 'COD'])->assertStatus(422);
        $this->assertSame(0, OrderModel::count());
    }

    public function test_switching_payment_choice_replaces_the_unpaid_order_and_keeps_a_single_use_coupon(): void
    {
        $this->customerWithCart();
        CouponModel::create([
            'coupon_code' => 'ONCE', 'discount_type' => 'percentage', 'discount_value' => 10,
            'status' => 'active', 'count' => 1, 'validity' => now()->addDay()->toDateString(),
        ]);

        $this->place(['payment_mode' => 'Prepaid', 'coupon_code' => 'ONCE'])->assertStatus(201);
        $this->place(['coupon_code' => 'ONCE'])->assertStatus(201);
        $this->place(['coupon_code' => 'ONCE'])->assertStatus(200); // same choice again re-opens it

        $this->assertSame(['cancelled', 'pending'], OrderModel::orderBy('id')->pluck('status')->all());
        $this->assertSame(0, (int) CouponModel::first()->count);
        $this->assertCount(2, PartCodFakeRazorpay::$created);
    }

    // ── payment events ───────────────────────────────────────────────────

    public function test_paying_the_advance_confirms_the_order_once(): void
    {
        $order = $this->paidAdvanceOrder();

        $this->assertSame('partially_paid', $order->payment_status);
        $this->assertSame('processing', $order->status);
        $this->assertSame(0, CartModel::count());

        $this->webhook('payment.captured', $order)->assertOk();
        $this->webhook('order.paid', $order)->assertOk();
        $this->webhook('payment.failed', $order, 'pay_OLD')->assertOk();
        $this->post('/api/razorpay/callback?order_id=' . $order->id, [
            'razorpay_order_id' => $order->razorpay_order_id,
            'razorpay_payment_id' => 'pay_FORGED',
            'razorpay_signature' => 'wrong',
        ]);

        $order->refresh();
        $this->assertSame('partially_paid', $order->payment_status);
        $this->assertSame(1, PaymentModel::count());
        $this->assertSame('paid', PaymentModel::first()->status);
        Mail::assertSent(OrderPlacedMail::class, 1);
    }

    public function test_messages_show_total_advance_and_balance(): void
    {
        $order = $this->paidAdvanceOrder();

        $this->assertSame('₹8,495.00 (paid ₹1,699.00, due on delivery ₹6,796.00)', WhatsAppService::orderAmount($order));
        $html = (new OrderPlacedMail($order->user, $order, []))->render();
        $this->assertStringContainsString('Partially paid', $html);
        $this->assertStringContainsString('1,699.00', $html);
        $this->assertStringContainsString('6,796.00', $html);
    }

    public function test_customer_cannot_cancel_or_delete_after_paying_the_advance(): void
    {
        $order = $this->paidAdvanceOrder();

        $this->postJson("/api/orders/{$order->id}/update-status", ['status' => 'cancelled'])->assertStatus(422);
        $this->deleteJson("/api/orders/{$order->id}")->assertStatus(403);
    }

    // ── courier ──────────────────────────────────────────────────────────

    public function test_delhivery_boxes_collect_exactly_the_balance(): void
    {
        $order = $this->paidAdvanceOrder();
        OrderItemModel::where('order_id', $order->id)->update(['quantity' => 3, 'price' => 2831.67]);
        $itemId = OrderItemModel::where('order_id', $order->id)->value('id');

        $enrich = new \ReflectionMethod(DelhiveryServiceController::class, 'enrichPackagesWithLineAmounts');
        $enrich->setAccessible(true);
        $controller = $this->app->make(DelhiveryServiceController::class);
        // the browser's own COD figure is ignored
        $boxes = array_fill(0, 3, ['order_item_id' => $itemId, 'cod_amount' => 99999]);

        $packages = $enrich->invoke($controller, $order->id, $boxes);
        $this->assertSame(6796.0, round(array_sum(array_column($packages, 'cod_amount')), 2));

        $order->update(['payment_status' => 'paid']);
        $packages = $enrich->invoke($controller, $order->id, $boxes);
        $this->assertEquals(0, array_sum(array_column($packages, 'cod_amount')));
    }

    public function test_multi_box_payload_cod_adds_up_to_mps_amount(): void
    {
        $order = [
            'order_no' => '1', 'total_amount' => 8495, 'cod_amount' => 6796, 'payment_mode' => 'COD',
            'customer_name' => 'R', 'customer_address' => 'A', 'pin' => '400001', 'city' => 'Mumbai', 'state' => 'MH',
            'phone' => '9876543210', 'order_date' => '2026-12-30', 'pickup_name' => 'HO', 'pickup_address' => 'P',
            'pickup_pin' => '121007', 'pickup_city' => 'F', 'pickup_state' => 'HR', 'pickup_phone' => '9876543210',
        ];
        $boxes = [['weight' => 1], ['weight' => 1]];
        $money = DelhiveryService::allocatePackageAmounts($boxes, 8495, 6796);
        $rows = DelhiveryService::composeCreatePayload($order, $boxes, $money, 'INV-1', ['W1', 'W2'], 'W1')['payload']['shipments'];

        $this->assertEquals(6796, array_sum(array_map('floatval', array_column($rows, 'cod_amount'))));
        $this->assertSame('6796', $rows[0]['mps_amount']);
        $this->assertSame('8495', $rows[0]['total_amount']);
    }

    public function test_delhivery_booking_waits_for_the_advance_and_shiprocket_is_blocked(): void
    {
        $this->customerWithCart();
        $this->place()->assertStatus(201);
        $order = OrderModel::first();

        $problem = new \ReflectionMethod(DelhiveryServiceController::class, 'partCodBookingProblem');
        $problem->setAccessible(true);
        $controller = $this->app->make(DelhiveryServiceController::class);
        $this->assertNotNull($problem->invoke($controller, $order));
        $this->payAdvance($order)->assertOk();
        $this->assertNull($problem->invoke($controller, $order->refresh()));

        $result = $this->app->make(ShiprocketBookingService::class)->book(['order_id' => $order->id, 'packages' => [['weight' => 1]]]);
        $this->assertSame(422, $result['status']);
        $this->assertSame(ShiprocketBookingService::PART_COD_BLOCKED, $result['body']['message']);
    }

    // ── admin ────────────────────────────────────────────────────────────

    public function test_admin_records_the_balance_once_and_cannot_set_the_status_by_hand(): void
    {
        $order = $this->paidAdvanceOrder();
        $this->postJson("/api/orders/{$order->id}/balance-received")->assertForbidden();

        Sanctum::actingAs($this->user('admin'));
        $statusRoute = collect(app('router')->getRoutes())
            ->first(fn ($r) => str_ends_with($r->getActionName(), 'InvoiceController@updateOrderStatus'));
        $this->assertNotNull($statusRoute);
        $method = collect($statusRoute->methods())->first(fn ($m) => $m !== 'HEAD');
        $this->json($method, '/' . str_replace('{id}', (string) $order->id, $statusRoute->uri()), ['payment_status' => 'paid'])
            ->assertStatus(422);
        $this->assertSame('partially_paid', $order->refresh()->payment_status);

        $this->postJson("/api/orders/{$order->id}/balance-received")->assertOk();
        $this->postJson("/api/orders/{$order->id}/balance-received")->assertStatus(422);

        $order->refresh();
        $this->assertSame('paid', $order->payment_status);
        $this->assertNotNull($order->balance_collected_at);
        $this->assertSame(0.0, $order->courierCodAmount());
        $this->assertEquals([1699, 6796], PaymentModel::orderBy('id')->pluck('amount')->map(fn ($a) => (float) $a)->all());
    }

    public function test_settings_are_admin_only_and_validated(): void
    {
        SettingModel::query()->delete();
        $this->assertFalse(SettingController::partCod()['enabled']);

        Sanctum::actingAs($this->user());
        $this->putJson('/api/settings/part-cod', ['enabled' => true, 'advance_percent' => 20])->assertForbidden();

        Sanctum::actingAs($this->user('admin'));
        $this->putJson('/api/settings/part-cod', ['enabled' => true, 'advance_percent' => 100])->assertStatus(422);
        $this->putJson('/api/settings/part-cod', ['enabled' => true, 'advance_percent' => 20, 'min_order' => 500, 'max_order' => 100])->assertStatus(422);
        $this->putJson('/api/settings/part-cod', ['enabled' => true, 'advance_percent' => 25, 'min_order' => 1000, 'max_order' => null])->assertOk();
        $this->getJson('/api/settings/part-cod')->assertOk()->assertJsonPath('data.advance_percent', 25);
    }
}
