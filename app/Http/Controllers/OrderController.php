<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\OrderModel;
use App\Models\OrderItemModel;
use App\Models\OrderShipment;
use App\Models\CartModel;
use App\Models\User;
use Carbon\Carbon;
use DB;
use App\Http\Controllers\RazorpayController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Mail\OrderPlacedMail;
use App\Mail\OrderStatusUpdate;
use App\Models\PaymentModel;
use App\Models\CouponModel;
use App\services\PartCodService;


class OrderController extends Controller
{
    //
    public function store(Request $request)
    {
        // Validate request data
        $request->validate([
            'status' => 'required|in:pending,processing,dispatched,completed,cancelled,refunded',
            'payment_status' => 'required|in:pending,paid,failed',
            // 'payment_status' => 'pending',
            'shipping_address' => 'required|string',
            'shipping_charge' => 'nullable|numeric|min:0',
            'payment_mode'    => 'nullable|in:Prepaid,COD,part_cod', // part_cod: advance online, balance on delivery
            'coupon_code' => 'nullable|string|max:100',
        ]);

        $user = Auth::user();
        $isAdmin = $user->role == 'admin';

        if ($isAdmin) {
            $request->validate([
                'user_id' => 'required|integer|exists:users,id',
            ]);
            $user_id =  $request->input('user_id');
        }

        else {
            $user_id =  $user->id;
        }

        // Fetch user details from User model
        $orderUser = User::find($user_id);
        if (!$orderUser) {
            return response()->json(['message' => 'User not found.'], 404);
        }

        $user_name = $orderUser->name;  // Fetch name
        $user_email = $orderUser->email;  // Fetch email
        $user_phone = $orderUser->mobile;  // Fetch mobile (Ensure the column exists in the `users` table)

        // A customer never chooses the state of their own order: it stays unpaid until Razorpay
        // confirms the payment (verify-payment / webhook / resync). Only admins may set it.
        $orderStatus   = $isAdmin ? $request->input('status', 'pending') : 'pending';
        $paymentStatus = $isAdmin ? $request->input('payment_status', 'pending') : 'pending';
        $paymentMode   = $request->input('payment_mode') ?: 'Prepaid';
        $isPartCod     = $paymentMode === OrderModel::MODE_PART_COD;

        // Customers either pay in full online or use Part COD; there is no COD without an advance.
        if (!$isAdmin && $paymentMode === 'COD') {
            return response()->json([
                'message' => 'Full cash on delivery is not available. Please pay online or choose Part COD.',
            ], 422);
        }

        if ($isPartCod) {
            if ($isAdmin) {
                return response()->json(['message' => 'Part COD orders can only be placed by the customer.'], 422);
            }
            // Asks Delhivery, so it runs before the cart is locked.
            $shipTo = $this->parseShippingAddress((string) $request->input('shipping_address'));
            $pincodeProblem = app(PartCodService::class)->pincodeProblem($shipTo['pin'] ?? null);
            if ($pincodeProblem !== null) {
                return response()->json(['message' => $pincodeProblem], 422);
            }
        }

        // Paid orders start in processing unless an admin explicitly chose another status.
        if (
            $paymentStatus === 'paid'
            && strtolower((string) $orderStatus) === 'pending'
            && (!$isAdmin || !$request->filled('status'))
        ) {
            $orderStatus = 'processing';
        }

        // Start a transaction to ensure all operations are atomic
        DB::beginTransaction();

        try{
            // Fetch all items from the cart for the user (locked, so a double-submit cannot
            // turn one cart into two orders)
            $cartItems = CartModel::where('user_id', (string)$user_id)->lockForUpdate()->get();

            // Check if the cart is empty
            if ($cartItems->isEmpty()) {
                DB::rollBack(); // 🔴 this was missing
                return response()->json(['message' => 'Sorry, cart is empty.'], 400);
            }

            // Only products that are live for sale can be ordered
            $productIds  = $cartItems->pluck('product_id')->unique();
            $purchasable = \App\Models\ProductModel::whereIn('id', $productIds)->where('is_ecommerce', true)->count();
            if ($purchasable !== $productIds->count()) {
                DB::rollBack();
                return response()->json([
                    'message' => 'One or more items in your cart are no longer available for purchase.',
                ], 422);
            }

            $variantIds = $cartItems->pluck('variant_id')->filter()->unique()->values();
            if ($variantIds->isNotEmpty()) {
                $enquiryVariants = \App\Models\ProductVariantModel::whereIn('id', $variantIds)
                    ->where('is_ecommerce', false)
                    ->exists();
                if ($enquiryVariants) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'One or more options in your cart are enquiry-only and cannot be purchased.',
                    ], 422);
                }
            }

            // Price every line on the server (never trust client totals)
            $lines = [];
            $totalAmount = 0.0;

            foreach ($cartItems as $cartItem) {
                $linePrice = $this->getFinalPrice($orderUser, $cartItem->product_id, $cartItem->variant_id);
                if ($linePrice <= 0) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'An item in your cart is no longer available. Please review your cart.',
                    ], 422);
                }
                $lines[] = [
                    'product_id' => (int) $cartItem->product_id,
                    'variant_id' => $cartItem->variant_id ? (int) $cartItem->variant_id : null,
                    'quantity'   => (int) $cartItem->quantity,
                    'price'      => $linePrice,
                ];
                $totalAmount += $linePrice * (int)$cartItem->quantity;
            }

            // ✅ COUPON: validate + apply discount on subtotal (products total)
            $couponCode = trim((string) $request->input('coupon_code', ''));
            $discountAmount = 0.0;
            $coupon = null;

            if ($couponCode !== '') {

                $coupon = CouponModel::query()
                    ->where('coupon_code', $couponCode)
                    ->redeemable($user_id)
                    ->lockForUpdate()
                    ->first();

                if (!$coupon) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'Invalid coupon or coupon expired / inactive.',
                    ], 422);
                }

                // (the remaining-uses check happens below, after a pending order for this same
                // cart has had the chance to be re-used — that order already holds its use)

                $discountAmount = $this->couponDiscount($coupon, $totalAmount);

                // Apply discount on subtotal only (not on shipping)
                $totalAmount = max(0, $totalAmount - $discountAmount);
            }

            // shipping charge from request (default 0)
            $shippingCharge = (float) $request->input('shipping_charge', 0);
            // Final payable amount in rupees
            $finalAmount = round((float) $totalAmount + (float) $shippingCharge, 2);

            // Part COD: only the advance is charged online
            $advanceAmount = null;
            $balanceAmount = null;
            if ($isPartCod) {
                $partCodProblem = app(PartCodService::class)
                    ->orderProblem($finalAmount, array_column($lines, 'variant_id'));
                if ($partCodProblem !== null) {
                    DB::rollBack();
                    return response()->json(['message' => $partCodProblem], 422);
                }
                $split = PartCodService::split($finalAmount, SettingController::partCod()['advance_percent']);
                $advanceAmount = $split['advance'];
                $balanceAmount = $split['balance'];
            }

            // Convert to paise for Razorpay (must be an exact integer; a plain (int) cast
            // truncates e.g. 599528.9999999999 to 599528 and the charge ends up 1 paisa short)
            $amountInPaise = (int) round(($isPartCod ? $advanceAmount : $finalAmount) * 100);

            if ($amountInPaise < 100) {
                DB::rollBack();
                return response()->json(['message' => 'Order total must be at least ₹1.'], 422);
            }

            // Retrying checkout with the same cart (payment window closed, page reloaded,
            // double click…) re-opens the pending order instead of creating duplicates.
            if ($paymentStatus === 'pending') {
                $openOrders = fn () => OrderModel::where('user_id', $user_id)
                    ->where('status', 'pending')
                    ->where('payment_status', 'pending')
                    ->where('razorpay_order_id', '!=', '')
                    ->where('shipping_address', $request->input('shipping_address'))
                    ->where('created_at', '>=', now()->subHours(6))
                    ->orderByDesc('id');

                // Same payment choice and same advance only: each Razorpay order has a fixed amount
                $existing = $openOrders()
                    ->when(
                        $isPartCod,
                        fn ($q) => $q->where('payment_mode', OrderModel::MODE_PART_COD)
                            ->where('advance_amount', $advanceAmount),
                        fn ($q) => $q->whereNull('payment_mode')
                    )
                    ->first();

                if ($existing && $this->orderMatchesCart($existing, $lines, $finalAmount)) {
                    DB::commit();

                    return response()->json([
                        'success' => true,
                        'message' => 'Order already created, continue with payment.',
                        'data' => [
                            'message' => 'Order already created, continue with payment.',
                            'data' => $this->orderPayload($existing, $orderUser),
                        ],
                    ], 200);
                }
            }

            // The customer changed the payment choice for this same cart: the new order replaces
            // the unpaid one, which also gives back the coupon use it was holding.
            if ($paymentStatus === 'pending') {
                $replaced = $openOrders()->first();
                if ($replaced && $this->orderMatchesCart($replaced, $lines, $finalAmount)) {
                    $replaced->status = 'cancelled';
                    $replaced->save();
                    if ($replaced->coupon_code) {
                        CouponModel::where('coupon_code', $replaced->coupon_code)->increment('count');
                        $coupon?->refresh();
                    }
                }
            }

            // "count" is the number of remaining uses: a NEW order needs one left
            if ($coupon && (int) $coupon->count <= 0) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Coupon usage limit exceeded.',
                ], 422);
            }

            // Call Razorpay Order API Before Saving Order in DB
            $razorpayController = app(RazorpayController::class);
            $razorpayRequest = new Request([
                'amount'   => $amountInPaise, // paise
                'currency' => 'INR'
            ]);
            $razorpayResponse = $razorpayController->createOrder($razorpayRequest);


            // Decode Razorpay response
            $razorpayData = json_decode($razorpayResponse->getContent(), true);

            if (!($razorpayData['success'] ?? false) || empty($razorpayData['order']['id'])) {
                DB::rollBack();
                return response()->json(['message' => 'Failed to create Razorpay order.'], 500);
            }

            $attr = \App\Support\TrafficAttribution::fromRequest($request);
            if ($attr['source'] === null) {
                $cartWithAttr = CartModel::where('user_id', (string) $user_id)
                    ->whereNotNull('source')
                    ->orderByDesc('updated_at')
                    ->first(['source', 'attribution']);
                if ($cartWithAttr) {
                    $attr = [
                        'source' => $cartWithAttr->source,
                        'attribution' => $cartWithAttr->attribution,
                    ];
                }
            }

            // Create the order record
            $order = OrderModel::create([
                'user_id' => $user_id,
                'total_amount' => $finalAmount, // include shipping
                'shipping_charge' => $shippingCharge, // if you have this column (recommended)
                'coupon_code' => $coupon?->coupon_code,
                'discount_amount' => round((float) $discountAmount, 2),
                'source' => $attr['source'],
                'attribution' => $attr['attribution'],
                'status' => $orderStatus,
                'payment_status' => $paymentStatus,
                'payment_mode' => $isPartCod ? OrderModel::MODE_PART_COD : null,
                'advance_amount' => $advanceAmount,
                'balance_amount' => $balanceAmount,
                'shipping_address' => $request->input('shipping_address'),
                'razorpay_order_id' => $razorpayData['order']['id'],
            ]);

            $ship = $this->parseShippingAddress((string) $order->shipping_address);

            // these three you asked for:
            $shippingPin   = $ship['pin'] ?? null;
            $shippingCity  = $ship['city'] ?? null;
            $shippingState = $ship['state'] ?? null;

            // (optional) if you want to use extracted customer name/phone instead of profile values:
            $shipCustomerName  = $ship['name']  ?: $user_name;
            $shipCustomerPhone = $ship['phone'] ?: $user_phone;

            // --- AUTO SHIP SETUP (runs when order is punched) ---
            OrderShipment::create([
                'order_id'        => $order->id,
                'user_id'         => $orderUser->id,
                'courier'         => 'delhivery',
                'status'          => 'setup',

                'customer_name'   => $shipCustomerName,   // optional override from shipping_address
                'customer_phone'  => $shipCustomerPhone,  // optional override from shipping_address
                'customer_email'  => $user_email,
                'shipping_address'=> $order->shipping_address,

                // if you have separate columns for pin/city/state then map them here:
                'shipping_pin'    => $shippingPin,
                'shipping_city'   => $shippingCity,
                'shipping_state'  => $shippingState,

                // Amounts
                'payment_mode'    => $isPartCod ? 'COD' : $paymentMode,
                'total_amount'    => $order->total_amount,
                'cod_amount'      => $isPartCod
                                    ? $balanceAmount
                                    : ($paymentMode === 'COD' ? $order->total_amount : 0),

                // Package summary (simple default)
                'quantity'        => $cartItems->sum('quantity'),
                'weight'          => null, // we can set in manual API
                'products_description' => 'Order #'.$order->id.' items',

                // Pickup resolved from Delhivery warehouses when booking
                'pickup_name'     => config('shipping.pickup.name', 'HANERI HO'),
                'pickup_address'  => config('shipping.pickup.address', ''),
                'pickup_pin'      => config('shipping.pickup.pin', ''),
                'pickup_city'     => config('shipping.pickup.city', ''),
                'pickup_state'    => config('shipping.pickup.state', ''),
                'pickup_phone'    => config('shipping.pickup.phone', ''),
            ]);

            // Add every priced cart line to the order items table
            foreach ($lines as $line) {
                OrderItemModel::create([
                    'order_id'   => $order->id,
                    'product_id' => $line['product_id'],
                    'variant_id' => $line['variant_id'],
                    'quantity'   => $line['quantity'],
                    'price'      => $line['price'], // lock the computed selling price
                ]);
            }

            // The cart is only emptied once the order is settled: for prepaid orders that happens
            // when the payment is confirmed (RazorpayController::markOrderPaid), so an abandoned or
            // failed payment does not lose the customer's cart.
            if ($paymentStatus === 'paid' || $paymentMode === 'COD') {
                CartModel::where('user_id', (string)$user_id)->delete();
            }

            /**
             * 🔹 Create initial payment record (in t_payment_records)
             * - status = same as order payment_status (usually "pending" here)
             * - method = Razorpay (or COD / Prepaid based on your logic)
             * - razorpay_payment_id will be filled later from webhook / callback
             */
            PaymentModel::create([
                'method'             => $isPartCod ? 'razorpay' : $request->input('payment_mode', 'razorpay'),
                'razorpay_payment_id'=> null,  // will be updated after successful payment
                'amount'             => $isPartCod ? $advanceAmount : $finalAmount, // the online part only
                'status'             => $paymentStatus,
                'order_id'           => $order->id,
                'razorpay_order_id'  => $order->razorpay_order_id,
                'user'               => $user_id, // assuming this column stores user_id
            ]);

            // Consume one use of the coupon (rolled back with everything else on failure)
            if ($coupon) {
                $coupon->decrement('count');
            }

            // Commit the transaction
            DB::commit();

            $payload = $this->orderPayload($order, $orderUser);

            // Return success response
            return response()->json([
                'success' => true,
                'message' => 'Order created successfully!',
                'data' => [
                    'message' => 'Order created successfully!',
                    'data' => $payload,
                ],
            ], 201);
        }

        catch(\Exception $e)
        {
            // Log the exception for debugging
            \Log::error('Failed to create order: ' . $e->getMessage());

            // In case of any failure, roll back the transaction
            DB::rollBack();

            // Return error response
            return response()->json([
                'message' => 'Failed to create order. Please try again.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Admin-only prepaid order create for testing (e.g. Delhivery booking).
     * Skips Razorpay and accepts line items directly — no customer cart required.
     */
    public function adminStore(Request $request)
    {
        $user = Auth::user();
        if (!$user || $user->role !== 'admin') {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'user_id'            => 'required|integer|exists:users,id',
            'shipping_address'   => 'required|string|min:10',
            'shipping_charge'    => 'nullable|numeric|min:0',
            'coupon_code'        => 'nullable|string|max:100',
            'items'              => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:t_products,id',
            'items.*.variant_id' => 'required|integer|exists:t_product_variants,id',
            'items.*.quantity'   => 'required|integer|min:1|max:100',
        ]);

        $orderUser = User::find($validated['user_id']);
        if (!$orderUser) {
            return response()->json(['message' => 'User not found.'], 404);
        }

        $paymentMode   = 'Prepaid';
        $paymentStatus = 'paid';
        $orderStatus   = 'processing';
        $shippingCharge = (float) ($validated['shipping_charge'] ?? 0);

        DB::beginTransaction();

        try {
            $productIds = collect($validated['items'])->pluck('product_id')->unique()->values();
            $purchasable = \App\Models\ProductModel::whereIn('id', $productIds)
                ->where('is_ecommerce', true)
                ->count();
            if ($purchasable !== $productIds->count()) {
                DB::rollBack();
                return response()->json([
                    'message' => 'One or more products are not available for purchase.',
                ], 422);
            }

            $lines = [];
            $totalAmount = 0.0;
            $totalQty = 0;

            foreach ($validated['items'] as $item) {
                $productId = (int) $item['product_id'];
                $variantId = (int) $item['variant_id'];
                $quantity  = (int) $item['quantity'];

                $variant = \App\Models\ProductVariantModel::where('id', $variantId)
                    ->where('product_id', $productId)
                    ->first();
                if (!$variant) {
                    DB::rollBack();
                    return response()->json([
                        'message' => "Variant {$variantId} does not belong to product {$productId}.",
                    ], 422);
                }

                $linePrice = $this->getFinalPrice($orderUser, $productId, $variantId);
                if ($linePrice <= 0) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'One or more items could not be priced for this customer.',
                    ], 422);
                }

                $lines[] = [
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'quantity'   => $quantity,
                    'price'      => $linePrice,
                ];
                $totalAmount += $linePrice * $quantity;
                $totalQty += $quantity;
            }

            $couponCode = trim((string) ($validated['coupon_code'] ?? ''));
            $discountAmount = 0.0;
            $coupon = null;

            if ($couponCode !== '') {
                $coupon = CouponModel::query()
                    ->where('coupon_code', $couponCode)
                    ->redeemable($orderUser->id)
                    ->lockForUpdate()
                    ->first();

                if (!$coupon) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'Invalid coupon or coupon expired / inactive.',
                    ], 422);
                }

                if ((int) $coupon->count <= 0) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'Coupon usage limit exceeded.',
                    ], 422);
                }

                if ($coupon->discount_type === 'percentage') {
                    $discountAmount = round($totalAmount * ((float) $coupon->discount_value / 100), 2);
                } else {
                    $discountAmount = (float) $coupon->discount_value;
                }

                $discountAmount = min($discountAmount, $totalAmount);
                $totalAmount = max(0, $totalAmount - $discountAmount);
            }

            $finalAmount = round((float) $totalAmount + (float) $shippingCharge, 2);
            if ($finalAmount < 1) {
                DB::rollBack();
                return response()->json(['message' => 'Order total must be at least ₹1.'], 422);
            }

            $manualRazorpayId = 'admin-manual-' . Str::uuid()->toString();

            $order = OrderModel::create([
                'user_id'           => $orderUser->id,
                'total_amount'      => $finalAmount,
                'shipping_charge'   => $shippingCharge,
                'coupon_code'       => $coupon?->coupon_code,
                'discount_amount'   => round((float) $discountAmount, 2),
                'status'            => $orderStatus,
                'payment_status'    => $paymentStatus,
                'shipping_address'  => $validated['shipping_address'],
                'razorpay_order_id' => $manualRazorpayId,
            ]);

            $ship = $this->parseShippingAddress((string) $order->shipping_address);
            $shippingPin   = $ship['pin'] ?? null;
            $shippingCity  = $ship['city'] ?? null;
            $shippingState = $ship['state'] ?? null;
            $shipCustomerName  = $ship['name']  ?: $orderUser->name;
            $shipCustomerPhone = $ship['phone'] ?: $orderUser->mobile;

            if (!$shippingPin || !preg_match('/^\d{6}$/', (string) $shippingPin)) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Shipping address must include a valid 6-digit pincode for Delhivery.',
                ], 422);
            }

            OrderShipment::create([
                'order_id'         => $order->id,
                'user_id'          => $orderUser->id,
                'courier'          => 'delhivery',
                'status'           => 'setup',
                'customer_name'    => $shipCustomerName,
                'customer_phone'   => $shipCustomerPhone,
                'customer_email'   => $orderUser->email,
                'shipping_address' => $order->shipping_address,
                'shipping_pin'     => $shippingPin,
                'shipping_city'    => $shippingCity,
                'shipping_state'   => $shippingState,
                'payment_mode'     => $paymentMode,
                'total_amount'     => $order->total_amount,
                'cod_amount'       => 0,
                'quantity'         => $totalQty,
                'weight'           => null,
                'products_description' => 'Order #'.$order->id.' items',
                'pickup_name'      => config('shipping.pickup.name', 'HANERI HO'),
                'pickup_address'   => config('shipping.pickup.address', ''),
                'pickup_pin'       => config('shipping.pickup.pin', ''),
                'pickup_city'      => config('shipping.pickup.city', ''),
                'pickup_state'     => config('shipping.pickup.state', ''),
                'pickup_phone'     => config('shipping.pickup.phone', ''),
            ]);

            foreach ($lines as $line) {
                OrderItemModel::create([
                    'order_id'   => $order->id,
                    'product_id' => $line['product_id'],
                    'variant_id' => $line['variant_id'],
                    'quantity'   => $line['quantity'],
                    'price'      => $line['price'],
                ]);
            }

            PaymentModel::create([
                'method'              => $paymentMode,
                'razorpay_payment_id' => null,
                'amount'              => $finalAmount,
                'status'              => $paymentStatus,
                'order_id'            => $order->id,
                'razorpay_order_id'   => $manualRazorpayId,
                'user'                => $orderUser->id,
            ]);

            if ($coupon) {
                $coupon->decrement('count');
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Prepaid order created successfully.',
                'data' => [
                    'order_id'        => $order->id,
                    'total_amount'    => $order->total_amount,
                    'status'          => $order->status,
                    'payment_status'  => $order->payment_status,
                    'payment_mode'    => $paymentMode,
                    'shipping_address'=> $order->shipping_address,
                    'user' => [
                        'id'     => $orderUser->id,
                        'name'   => $orderUser->name,
                        'email'  => $orderUser->email,
                        'mobile' => $orderUser->mobile,
                    ],
                ],
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Admin prepaid order create failed: ' . $e->getMessage());

            return response()->json([
                'message' => 'Failed to create order. Please try again.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Checkout: what Part COD would look like for the signed-in customer's cart. Display only,
     * store() works everything out again when the order is placed.
     */
    public function paymentOptions(Request $request)
    {
        $data = $request->validate([
            'pincode' => 'nullable|string|max:10',
            'coupon_code' => 'nullable|string|max:100',
            'shipping_charge' => 'nullable|numeric|min:0',
        ]);

        $user = Auth::user();
        $settings = SettingController::partCod();
        $partCod = [
            'enabled' => $settings['enabled'],
            'available' => false,
            'reason' => null,
            'advance_percent' => $settings['advance_percent'],
            'pay_now' => null,
            'pay_on_delivery' => null,
        ];

        $total = 0.0;
        if ($settings['enabled']) {
            $variantIds = [];
            foreach (CartModel::where('user_id', (string) $user->id)->get() as $cartItem) {
                $total += $this->getFinalPrice($user, (int) $cartItem->product_id, $cartItem->variant_id ? (int) $cartItem->variant_id : null)
                    * (int) $cartItem->quantity;
                $variantIds[] = $cartItem->variant_id ? (int) $cartItem->variant_id : null;
            }

            $code = trim((string) ($data['coupon_code'] ?? ''));
            $coupon = $code !== ''
                ? CouponModel::query()->where('coupon_code', $code)->redeemable($user->id)->first()
                : null;
            if ($coupon) {
                $total = max(0, $total - $this->couponDiscount($coupon, $total));
            }
            $total = round($total + (float) ($data['shipping_charge'] ?? 0), 2);

            $service = app(PartCodService::class);
            $partCod['reason'] = $service->orderProblem($total, $variantIds)
                ?? $service->pincodeProblem($data['pincode'] ?? null);
            if ($partCod['reason'] === null) {
                $split = PartCodService::split($total, $settings['advance_percent']);
                $partCod['available'] = true;
                $partCod['pay_now'] = $split['advance'];
                $partCod['pay_on_delivery'] = $split['balance'];
            }
        }

        return response()->json([
            'success' => true,
            'data' => ['total_amount' => $total, 'part_cod' => $partCod],
        ]);
    }

    // Coupon value in rupees on the products total, never more than that total
    private function couponDiscount(CouponModel $coupon, float $subtotal): float
    {
        $discount = $coupon->discount_type === 'percentage'
            ? round($subtotal * ((float) $coupon->discount_value / 100), 2)
            : (float) $coupon->discount_value;

        return min($discount, $subtotal);
    }

    // Data the checkout needs to open Razorpay for an order
    private function orderPayload(OrderModel $order, User $orderUser): array
    {
        return [
            'order_id' => $order->id,
            'total_amount' => $order->total_amount,
            'status' => $order->status,
            'payment_status' => $order->payment_status,
            'shipping_address' => $order->shipping_address,
            'razorpay_order_id' => $order->razorpay_order_id,
            // exact amount of the Razorpay order (paise) and the public key it was created with,
            // so checkout always uses the matching test/live pair from the server configuration
            'razorpay_amount' => (int) round($order->onlineAmount() * 100),
            'payment_mode' => $order->payment_mode,
            'advance_amount' => $order->advance_amount,
            'balance_amount' => $order->balance_amount,
            'razorpay_key' => config('services.razorpay.key'),
            'name' => $orderUser->name,
            'email' => $orderUser->email,
            'phone' => $orderUser->mobile,
        ];
    }

    // Does an existing pending order describe exactly the current cart (same lines, prices and total)?
    private function orderMatchesCart(OrderModel $order, array $lines, float $finalAmount): bool
    {
        if (abs((float) $order->total_amount - $finalAmount) > 0.005) {
            return false;
        }

        $key = fn ($product, $variant, $qty, $price) => implode('|', [
            (int) $product,
            (int) $variant,
            (int) $qty,
            number_format((float) $price, 2, '.', ''),
        ]);

        $mine = collect($lines)
            ->map(fn ($l) => $key($l['product_id'], $l['variant_id'], $l['quantity'], $l['price']))
            ->sort()->values()->all();

        $theirs = OrderItemModel::where('order_id', $order->id)->get()
            ->map(fn ($i) => $key($i->product_id, $i->variant_id, $i->quantity, $i->price))
            ->sort()->values()->all();

        return $mine === $theirs;
    }

    // Address parse
    private function parseShippingAddress(string $raw): array
    {
        // Example raw:
        // "Dhruv Taneja, 9310449009, Faridabad, Haryana, India, 121007, 1157, Sector 15"

        $parts = array_values(array_filter(array_map('trim', explode(',', $raw)), fn($v) => $v !== ''));

        $name    = $parts[0] ?? null;
        $phone   = $parts[1] ?? null;
        $city    = $parts[2] ?? null;
        $state   = $parts[3] ?? null;
        $country = $parts[4] ?? null;
        $pin     = $parts[5] ?? null;

        // Everything after pin is address parts
        $addrParts = array_slice($parts, 6);

        // As per your requirement:
        // address line 1 = "1157, Sector 15" (take next 2 parts if available)
        // if more than that => address line 2
        $line1 = null;
        $line2 = null;

        if (count($addrParts) >= 2) {
            $line1 = trim($addrParts[0] . ', ' . $addrParts[1]);
            $line2 = count($addrParts) > 2 ? trim(implode(', ', array_slice($addrParts, 2))) : null;
        } elseif (count($addrParts) === 1) {
            $line1 = $addrParts[0];
        }

        return [
            'name'     => $name,
            'phone'    => $phone,
            'city'     => $city,
            'state'    => $state,
            'country'  => $country,
            'pin'      => $pin,
            'line1'    => $line1,
            'line2'    => $line2,
            'parts'    => $parts,
        ];
    }
    // Add this helper if you don’t already have it in this controller
    private function price(float $regular, float $discountPercent = 0): float
    {
        $discountPercent = max(0, min(100, (float)$discountPercent));
        $selling = $regular * (1 - ($discountPercent / 100));
        return round($selling, 2);
    }
    // Replace your getFinalPrice with this version (note it needs $user)
    private function getFinalPrice(User $user, int $product_id, ?int $variant_id = null): float
    {
        $product = \App\Models\ProductModel::find($product_id);
        if (!$product) {
            return 0.0;
        }

        // If no variant, you can decide how to price (product price or 0). Here we keep product price.
        if (!$variant_id) {
            return (float)($product->price ?? 0);
        }

        $variant = \App\Models\ProductVariantModel::find($variant_id);
        if (!$variant) {
            return 0.0;
        }

        // 1) User-specific discount (per user + variant)
        $userDiscount = \App\Models\UsersDiscountModel::where('user_id', $user->id)
            ->where('product_variant_id', $variant->id)
            ->value('discount'); // percentage or null

        // 2) Fallback to role-based discount on the variant
        if ($userDiscount === null) {
            switch ($user->role) {
                case 'customer':
                    $userDiscount = $variant->customer_discount;
                    break;
                case 'dealer':
                    $userDiscount = $variant->dealer_discount;
                    break;
                case 'architect':
                    $userDiscount = $variant->architect_discount;
                    break;
                default:
                    $userDiscount = 0;
                    break;
            }
        }

        // Base is variant->regular_price (mirrors your cart logic)
        $regular = (float) ($variant->regular_price ?? 0);
        return $this->price($regular, (float)$userDiscount);
    }

    // public function store(Request $request)
    // {
    //     // Validate request data
    //     $request->validate([
    //         'status' => 'required|in:pending,completed,cancelled,refunded',
    //         // 'payment_status' => 'required|in:pending,paid,failed',
    //         'payment_status' => 'pending',
    //         'shipping_address' => 'required|string',
    //         'shipping_charge' => 'nullable|numeric|min:0',
    //         'payment_mode'    => 'nullable|in:Prepaid,COD', // optional, but helpful
    //     ]);

    //     $user = Auth::user(); 

    //     if ($user->role == 'admin') {
    //         $request->validate([
    //             'user_id' => 'required|integer|exists:users,id',
    //         ]);  
    //         $user_id =  $request->input('user_id');
    //     }

    //     else {
    //         $user_id =  $user->id;
    //     }

    //     // Fetch user details from User model
    //     $orderUser = User::find($user_id);
    //     if (!$orderUser) {
    //         return response()->json(['message' => 'User not found.'], 404);
    //     }

    //     $user_name = $orderUser->name;  // Fetch name
    //     $user_email = $orderUser->email;  // Fetch email
    //     $user_phone = $orderUser->mobile;  // Fetch mobile (Ensure the column exists in the `users` table)

    //     // Start a transaction to ensure all operations are atomic
    //     DB::beginTransaction();

    //     try{
    //         // Fetch all items from the cart for the user
    //         // $cartItems = CartModel::where('user_id', $user_id)->get();
    //         $cartItems = CartModel::where('user_id', (string)$user_id)->get();


    //         // Check if the cart is empty
    //         if ($cartItems->isEmpty()) {
    //             DB::rollBack(); // 🔴 this was missing
    //             return response()->json(['message' => 'Sorry, cart is empty.'], 400);
    //         }

    //         // Calculate the total amount by iterating through the cart items
    //         $totalAmount = 0.0;

    //         foreach ($cartItems as $cartItem) {
    //             $linePrice = $this->getFinalPrice($orderUser, $cartItem->product_id, $cartItem->variant_id);
    //             $totalAmount += $linePrice * (int)$cartItem->quantity;
    //         }
            
    //         // shipping charge from request (default 0)
    //         $shippingCharge = (float) $request->input('shipping_charge', 0);
    //         // Final payable amount in rupees
    //         $finalAmount = (float) $totalAmount + (float) $shippingCharge;

    //         // Convert to paise for Razorpay (must be integer)
    //         // $amountInPaise = (int) round($finalAmount * 100);
    //         $amountInPaise = (int) ($finalAmount * 100);

    //         // Call Razorpay Order API Before Saving Order in DB
    //         $razorpayController = new RazorpayController(); 
    //         $razorpayRequest = new Request([
    //             'amount'   => $amountInPaise, // paise
    //             'currency' => 'INR'
    //         ]);
    //         $razorpayResponse = $razorpayController->createOrder($razorpayRequest);


    //         // Decode Razorpay response
    //         $razorpayData = json_decode($razorpayResponse->getContent(), true);

    //         if (!($razorpayData['success'] ?? false) || empty($razorpayData['order']['id'])) {
    //             DB::rollBack();
    //             return response()->json(['message' => 'Failed to create Razorpay order.'], 500);
    //         }

    //         // Create the order record
    //         $order = OrderModel::create([
    //             'user_id' => $user_id,
    //             'total_amount' => $finalAmount, // include shipping
    //             'shipping_charge' => $shippingCharge, // if you have this column (recommended)
    //             'status' => $request->input('status', 'pending'),
    //             'payment_status' => $request->input('payment_status', 'pending'),
    //             'shipping_address' => $request->input('shipping_address'),
    //             'razorpay_order_id' => $razorpayData['order']['id'],
    //         ]);

    //         // --- AUTO SHIP SETUP (runs when order is punched) ---
    //         OrderShipment::create([
    //             'order_id'        => $order->id,
    //             'user_id'         => $orderUser->id,
    //             'courier'         => 'delhivery',
    //             'status'          => 'setup',

    //             'customer_name'   => $user_name,
    //             'customer_phone'  => $user_phone,
    //             'customer_email'  => $user_email,
    //             'shipping_address'=> $order->shipping_address,

    //             // if you have separate columns for pin/city/state then map them here:
    //             'shipping_pin'    => $order->shipping_pin ?? null,
    //             'shipping_city'   => $order->shipping_city ?? null,
    //             'shipping_state'  => $order->shipping_state ?? null,

    //             // Amounts
    //             'payment_mode'    => $request->input('payment_mode', 'Prepaid'), // if you store it somewhere
    //             'total_amount'    => $order->total_amount,
    //             'cod_amount'      => $request->input('payment_mode') === 'COD'
    //                                 ? $order->total_amount
    //                                 : 0,

    //             // Package summary (simple default)
    //             'quantity'        => $cartItems->sum('quantity'),
    //             'weight'          => null, // we can set in manual API
    //             'products_description' => 'Order #'.$order->id.' items',

    //             // Pickup info – if you have configured somewhere, you can fill from config
    //             'pickup_location_id' => config('shipping.default_pickup.location_id', 1),
    //             'pickup_name'     => config('shipping.default_pickup.name', 'Default Pickup'),
    //             'pickup_address'  => config('shipping.default_pickup.address', ''),
    //             'pickup_pin'      => config('shipping.default_pickup.pin', ''),
    //             'pickup_city'     => config('shipping.default_pickup.city', ''),
    //             'pickup_state'    => config('shipping.default_pickup.state', ''),
    //             'pickup_phone'    => config('shipping.default_pickup.phone', ''),
    //         ]);

    //         // Iterate through each cart item to add it to the order items table
    //         foreach ($cartItems as $cartItem) {
    //             $linePrice = $this->getFinalPrice($orderUser, $cartItem->product_id, $cartItem->variant_id);

    //             OrderItemModel::create([
    //                 'order_id'   => $order->id,
    //                 'product_id' => $cartItem->product_id,
    //                 'variant_id' => $cartItem->variant_id,
    //                 'quantity'   => $cartItem->quantity,
    //                 'price'      => $linePrice, // lock the computed selling price
    //             ]);
    //         }

    //         // After successfully adding order items, delete the cart items
    //         CartModel::where('user_id', (string)$user_id)->delete();
    //         /**
    //          * 🔹 Create initial payment record (in t_payment_records)
    //          * - status = same as order payment_status (usually "pending" here)
    //          * - method = Razorpay (or COD / Prepaid based on your logic)
    //          * - razorpay_payment_id will be filled later from webhook / callback
    //          */
    //         PaymentModel::create([
    //             'method'             => $request->input('payment_mode', 'razorpay'),
    //             'razorpay_payment_id'=> null,  // will be updated after successful payment
    //             'amount'             => $finalAmount,
    //             'status'             => $request->input('payment_status', 'pending'),
    //             'order_id'           => $order->id,
    //             'razorpay_order_id'  => $order->razorpay_order_id,
    //             'user'               => $user_id, // assuming this column stores user_id
    //         ]);

    //         // Commit the transaction
    //         DB::commit();

    //         // Build line items for the email (with product/variant names)
    //         $items = OrderItemModel::with(['product:id,name', 'variant:id,variant_type,variant_value'])
    //             ->where('order_id', $order->id)
    //             ->get()
    //             ->map(function($it) {
    //                 // Build a human label like "Size: Large" (fallbacks handled)
    //                 $vType  = optional($it->variant)->variant_type;
    //                 $vValue = optional($it->variant)->variant_value;
    //                 $variantLabel = $vValue
    //                     ? ($vType ? ($vType . ': ' . $vValue) : $vValue)
    //                     : null;

    //                 return [
    //                     'name'    => optional($it->product)->name ?? ('Product #'.$it->product_id),
    //                     'variant' => $variantLabel,
    //                     'qty'     => (int) $it->quantity,
    //                     'price'   => (float) $it->price,
    //                     'total'   => (float) $it->price * (int)$it->quantity,
    //                 ];
    //             })
    //             ->toArray();

    //         // Prepare response
    //         $response = [
    //             'message' => 'Order created successfully!',
    //             'data' => [
    //                 'order_id' => $order->id,
    //                 'total_amount' => $order->total_amount,
    //                 'status' => $order->status,
    //                 'payment_status' => $order->payment_status,
    //                 'shipping_address' => $order->shipping_address,
    //                 'razorpay_order_id' => $order->razorpay_order_id,
    //                 'name' => $user_name,
    //                 'email' => $user_email, 
    //                 'phone' => $user_phone, 
    //             ]
    //         ];

    //         // Return success response
    //         return response()->json(['message' => 'Order created successfully!', 'data' => $response], 201);
    //     }

    //     catch(\Exception $e)
    //     {
    //         // Log the exception for debugging
    //         \Log::error('Failed to create order: ' . $e->getMessage());

    //         // In case of any failure, roll back the transaction
    //         DB::rollBack();

    //         // Return error response
    //         return response()->json(['message' => 'Failed to create order. Please try again.', 'error' => $e->getMessage()], 500);
    //     }
    // }

    // View all orders for a user
    public function index(Request $request)
    {
        try {
            $user = Auth::user();

            if (! $user) {
                return response()->json([
                    'message' => 'Unauthenticated.',
                    'error'   => 'User not found.',
                ], 401);
            }

            // If the user is an admin, validate user_id in the request
            if ($user->role === 'admin') {
                $request->validate([
                    'user_id' => 'required|integer|exists:users,id',
                ]);
                $user_id = $request->input('user_id');
            } else {
                $user_id = $user->id;
            }

            $orders = OrderModel::with(['items', 'user', 'invoiceFile'])
                ->where('user_id', $user_id)
                ->orderByDesc('id')
                ->get()
                ->map(function ($order) {
                    // 1) Build invoice URL (prefer DB row, fallback to pattern)
                    $invoiceId  = $order->invoice_id;
                    $invoiceUrl = null;

                    if ($order->invoiceFile && $order->invoiceFile->file_path) {
                        $invoiceUrl = asset('storage/' . $order->invoiceFile->file_path);
                    } elseif ($invoiceId) {
                        $invoiceNumber = 'HAN-INV-' . str_pad($order->id, 6, '0', STR_PAD_LEFT);
                        $relativePath  = 'upload/order_invoice/' . $invoiceNumber . '.pdf';
                        $invoiceUrl    = asset('storage/' . $relativePath);
                    }

                    // 2) Hide unwanted fields from items
                    if ($order->items) {
                        $order->items->makeHidden(['id', 'created_at', 'updated_at']);
                    }

                    // 3) Hide unwanted fields from user
                    if ($order->user) {
                        $order->user->makeHidden(['id', 'created_at', 'updated_at']);
                    }

                    // 4) Hide internal fields from order
                    $order->makeHidden([
                        'created_at',
                        'updated_at',
                        'invoiceFile',
                    ]);

                    $order->order_date = $order->created_at->toDateString(); // or format it as needed
                    $order->return = true;  // You can change this if needed to a dynamic value
                    
                    // 5) Attach clean invoice data
                    $order->invoice = [
                        'id'  => $invoiceId,
                        'url' => $invoiceUrl,
                    ];

                    return $order;
                });

            return response()->json([
                'message' => $orders->isNotEmpty()
                    ? 'Orders fetched successfully!'
                    : 'No orders found.',
                'data'    => $orders,
                'count'   => $orders->count(),
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Orders index error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'An error occurred while fetching orders.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Customer: re-check Razorpay for a pending/failed order and mark paid if captured.
     */
    public function resyncPayment($orderId)
    {
        try {
            $user = Auth::user();
            if (! $user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthenticated.',
                ], 401);
            }

            $order = OrderModel::where('id', $orderId)
                ->where('user_id', $user->id)
                ->first();

            if (! $order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order not found.',
                ], 404);
            }

            if ($order->isConfirmedByPayment()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Payment is already confirmed.',
                    'data' => [
                        'order_id' => $order->id,
                        'payment_status' => $order->payment_status,
                        'status' => $order->status,
                        'synced' => false,
                    ],
                ], 200);
            }

            $razorpayOrderId = trim((string) ($order->razorpay_order_id ?? ''));
            if ($razorpayOrderId === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'No Razorpay order linked to this order.',
                ], 422);
            }

            $razorpay = app(RazorpayController::class);
            $api = new \Razorpay\Api\Api(
                config('services.razorpay.key'),
                config('services.razorpay.secret')
            );

            $paymentsPayload = $api->order->fetch($razorpayOrderId)->payments();
            $payments = is_array($paymentsPayload)
                ? ($paymentsPayload['items'] ?? [])
                : (method_exists($paymentsPayload, 'toArray')
                    ? ($paymentsPayload->toArray()['items'] ?? [])
                    : []);

            $captured = null;
            foreach ($payments as $payment) {
                $row = is_array($payment) ? $payment : (array) $payment;
                $status = strtolower((string) ($row['status'] ?? ''));
                if (in_array($status, ['captured', 'authorized'], true)) {
                    // Prefer captured; keep searching for captured over authorized
                    if ($status === 'captured') {
                        $captured = $row;
                        break;
                    }
                    $captured = $captured ?? $row;
                }
            }

            if (! $captured) {
                return response()->json([
                    'success' => true,
                    'message' => 'No successful payment found on Razorpay yet. If you just paid, wait a moment and try again.',
                    'data' => [
                        'order_id' => $order->id,
                        'payment_status' => $order->payment_status,
                        'status' => $order->status,
                        'synced' => false,
                    ],
                ], 200);
            }

            $paymentId = (string) ($captured['id'] ?? '');
            $method = strtolower((string) ($captured['method'] ?? 'razorpay'));

            // If only authorized, attempt capture when auto-capture might have failed
            if (strtolower((string) ($captured['status'] ?? '')) === 'authorized' && $paymentId !== '') {
                try {
                    $amount = (int) ($captured['amount'] ?? 0);
                    if ($amount > 0) {
                        $api->payment->fetch($paymentId)->capture(['amount' => $amount]);
                        $captured['status'] = 'captured';
                    }
                } catch (\Throwable $e) {
                    Log::warning('Razorpay resync capture failed', [
                        'order_id' => $order->id,
                        'payment_id' => $paymentId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $razorpay->applyCapturedPayment(
                (int) $order->id,
                $razorpayOrderId,
                $paymentId !== '' ? $paymentId : null,
                $method !== '' ? $method : null
            );

            $order->refresh();

            return response()->json([
                'success' => true,
                'message' => $order->isPartiallyPaid()
                    ? 'Advance payment synced successfully. Your order is confirmed.'
                    : 'Payment synced successfully. Your order is now marked as paid.',
                'data' => [
                    'order_id' => $order->id,
                    'payment_status' => $order->payment_status,
                    'status' => $order->status,
                    'synced' => true,
                ],
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Order payment resync failed', [
                'order_id' => $orderId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Could not sync payment right now. Please try again later.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Customer: confirm a Razorpay Checkout payment. The browser hands over the payment id and
     * signature Razorpay returned; only a valid HMAC signature (made with the account secret) marks
     * the order paid, so a customer cannot claim a payment they never made.
     */
    public function verifyPayment(Request $request, $orderId)
    {
        $data = $request->validate([
            'razorpay_order_id'   => 'required|string',
            'razorpay_payment_id' => 'required|string',
            'razorpay_signature'  => 'required|string',
        ]);

        $user = Auth::user();

        $order = OrderModel::where('id', $orderId)->where('user_id', $user->id)->first();
        if (! $order) {
            return response()->json(['success' => false, 'message' => 'Order not found.'], 404);
        }

        $secret = (string) config('services.razorpay.secret');
        if ($secret === '') {
            // An empty secret would make every signature forgeable
            Log::error('Razorpay verify-payment rejected: RAZORPAY_SECRET is not set');
            return response()->json(['success' => false, 'message' => 'Payment gateway is not configured.'], 500);
        }

        if (! hash_equals((string) $order->razorpay_order_id, $data['razorpay_order_id'])) {
            return response()->json(['success' => false, 'message' => 'This payment does not belong to the order.'], 422);
        }

        $expected = hash_hmac('sha256', $data['razorpay_order_id'] . '|' . $data['razorpay_payment_id'], $secret);
        if (! hash_equals($expected, $data['razorpay_signature'])) {
            Log::warning('Razorpay verify-payment: signature mismatch', ['order_id' => $order->id]);
            return response()->json(['success' => false, 'message' => 'Payment verification failed.'], 422);
        }

        // Idempotent: marks order + payment paid, empties the cart, sends the confirmation email once.
        // The payment method is filled in later by the webhook.
        app(RazorpayController::class)->applyCapturedPayment(
            (int) $order->id,
            (string) $order->razorpay_order_id,
            $data['razorpay_payment_id'],
            null
        );

        $order->refresh();

        return response()->json([
            'success' => true,
            'message' => 'Payment verified successfully.',
            'data'    => [
                'order_id'       => $order->id,
                'payment_status' => $order->payment_status,
                'status'         => $order->status,
            ],
        ], 200);
    }

    // Update order & payment statuses (user side on punched order)
    public function statusUpdate(Request $request, $orderId)
    {
        $validated = $request->validate([
            'status'          => 'nullable|string|in:pending,processing,dispatched,completed,cancelled,refunded',
            'payment_status'  => 'nullable|string|in:pending,paid,failed,refunded',
            'delivery_status' => 'nullable|string|in:pending,accepted,arrived,completed,cancelled',
        ]);

        if (
            !array_key_exists('status', $validated) &&
            !array_key_exists('payment_status', $validated) &&
            !array_key_exists('delivery_status', $validated)
        ) {
            return response()->json([
                'code'    => 400,
                'success' => false,
                'message' => 'No status fields provided to update.',
                'data'    => [],
            ], 400);
        }

        try {
            DB::beginTransaction();

            $user = Auth::user();

            // Fetch order belonging to logged-in user
            $order = OrderModel::with('payments')
                ->where('id', $orderId)
                ->where('user_id', $user->id)
                ->first();

            if (!$order) {
                DB::rollBack();
                return response()->json([
                    'code'    => 404,
                    'success' => false,
                    'message' => 'Order not found for this user.',
                    'data'    => [],
                ], 404);
            }

            // Customers must not be able to mark their own order paid/completed or change the
            // delivery state (payment is confirmed by verify-payment / webhook, the rest by admin).
            // The only thing a customer may do here is cancel an order that is still unpaid.
            if ($user->role !== 'admin') {
                $cancelOnly = ($validated['status'] ?? null) === 'cancelled'
                    && !array_key_exists('payment_status', $validated)
                    && !array_key_exists('delivery_status', $validated);

                if (!$cancelOnly) {
                    DB::rollBack();
                    return response()->json([
                        'code'    => 403,
                        'success' => false,
                        'message' => 'You are not allowed to change payment or delivery status.',
                        'data'    => [],
                    ], 403);
                }

                if ($order->isConfirmedByPayment() || $order->status !== 'pending') {
                    DB::rollBack();
                    return response()->json([
                        'code'    => 422,
                        'success' => false,
                        'message' => 'This order can no longer be cancelled.',
                        'data'    => [],
                    ], 422);
                }
            }

            $oldStatus = strtolower((string) $order->status);
            $oldPaymentStatus = strtolower((string) $order->payment_status);

            // 🔹 Update order fields
            if (array_key_exists('status', $validated)) {
                $order->status = $validated['status'];
            }

            if (array_key_exists('payment_status', $validated)) {
                $order->payment_status = $validated['payment_status'];
                // Paid orders move from pending → processing unless status was also set.
                if (
                    $validated['payment_status'] === 'paid'
                    && !array_key_exists('status', $validated)
                    && $oldStatus === 'pending'
                ) {
                    $order->status = 'processing';
                }
            }

            if (array_key_exists('delivery_status', $validated)) {
                $order->delivery_status = $validated['delivery_status'];
            }

            $order->save();

            // 🔹 Update payment records IF payment_status sent
            if (array_key_exists('payment_status', $validated)) {
                // adjust 'status' to your actual column name if needed
                $order->payments()->update([
                    'status' => $validated['payment_status'],
                ]);
            }

            DB::commit();

            $newStatus = strtolower((string) $order->status);
            $newPaymentStatus = strtolower((string) $order->payment_status);
            $statusChanged = $newStatus !== $oldStatus || $newPaymentStatus !== $oldPaymentStatus;

            if ($statusChanged) {
                $order->loadMissing('user');
                $orderUser = $order->user;

                // The Razorpay refund.processed webhook already sent "Refund Processed" for this refund.
                $refundStatusChanged = ($newStatus === 'refunded' && $oldStatus !== 'refunded')
                    || ($newPaymentStatus === 'refunded' && $oldPaymentStatus !== 'refunded');
                $refundAlreadyNotified = $refundStatusChanged && ! empty($order->razorpay_refund_id);

                if ($orderUser && ! empty($orderUser->email) && ! $refundAlreadyNotified) {
                    $mailable = null;
                    $mailableClass = OrderStatusUpdate::class;
                    $mailSubject = 'Order Status Updated - Order #' . $order->id;

                    if ($newStatus === 'cancelled' && $oldStatus !== 'cancelled') {
                        $note = $oldPaymentStatus === 'paid'
                            ? 'Your refund will be initiated shortly to your original payment method.'
                            : 'No payment was charged for this order.';
                        $mailable = new \App\Mail\OrderCancelledMail($order, $orderUser, $note);
                        $mailableClass = \App\Mail\OrderCancelledMail::class;
                        $mailSubject = $mailable->subjectLine();
                    } elseif (
                        ($newStatus === 'refunded' && $oldStatus !== 'refunded')
                        || ($newPaymentStatus === 'refunded' && $oldPaymentStatus !== 'refunded')
                    ) {
                        $mailable = new \App\Mail\OrderRefundedMail($order, $orderUser);
                        $mailableClass = \App\Mail\OrderRefundedMail::class;
                        $mailSubject = $mailable->subjectLine();
                    } elseif ($newPaymentStatus === 'failed' && $oldPaymentStatus !== 'failed') {
                        $mailable = new \App\Mail\PaymentFailedMail($order, $orderUser);
                        $mailableClass = \App\Mail\PaymentFailedMail::class;
                        $mailSubject = $mailable->subjectLine();
                    } else {
                        $mailable = new OrderStatusUpdate(
                            $order,
                            $orderUser,
                            (string) $order->status,
                            (string) $order->payment_status
                        );
                    }

                    try {
                        Mail::to($orderUser->email)->send($mailable);
                        \App\Models\EmailLog::record($orderUser->email, $mailableClass, 'sent', [
                            'recipient_user_id' => $orderUser->id,
                            'subject' => $mailSubject,
                        ]);
                    } catch (\Throwable $mailErr) {
                        \Log::warning($mailableClass . ' email failed for order ' . $order->id . ': ' . $mailErr->getMessage());
                        \App\Models\EmailLog::record($orderUser->email, $mailableClass, 'failed', [
                            'recipient_user_id' => $orderUser->id,
                            'subject' => $mailSubject,
                            'error_message' => $mailErr->getMessage(),
                        ]);
                    }
                }

                if ($orderUser && ! empty($orderUser->mobile) && ! $refundAlreadyNotified) {
                    if ($newStatus === 'cancelled' && $oldStatus !== 'cancelled') {
                        $note = $oldPaymentStatus === 'paid'
                            ? 'Your refund will be initiated shortly to your original payment method.'
                            : 'No payment was charged for this order.';
                        $accessToken = app(\App\services\OrderAccessService::class)->tokenFor($orderUser, $order);
                        \App\services\WhatsAppService::sendOrderCancelled(
                            (string) $orderUser->mobile,
                            (string) $orderUser->name,
                            (string) $order->id,
                            \App\services\WhatsAppService::orderProducts($order),
                            $accessToken,
                            $note
                        );
                    } elseif (
                        ($newStatus === 'refunded' && $oldStatus !== 'refunded')
                        || ($newPaymentStatus === 'refunded' && $oldPaymentStatus !== 'refunded')
                    ) {
                        \App\services\WhatsAppService::sendOrderRefunded(
                            (string) $orderUser->mobile,
                            (string) $orderUser->name,
                            (string) $order->id,
                            \App\services\WhatsAppService::orderProducts($order),
                            (float) $order->total_amount,
                            app(\App\services\OrderAccessService::class)->tokenFor($orderUser, $order)
                        );
                    } elseif ($newPaymentStatus === 'failed' && $oldPaymentStatus !== 'failed') {
                        \App\services\WhatsAppService::sendPaymentFailed(
                            (string) $orderUser->mobile,
                            (string) $orderUser->name,
                            (string) $order->id,
                            (float) $order->total_amount,
                            app(\App\services\OrderAccessService::class)->tokenFor($orderUser, $order)
                        );
                    }
                }
            }

            // ⬇️ VERY IMPORTANT: reload payments so response is fresh
            $order->load('payments');

            // Optional: hide unwanted fields
            $order->makeHidden(['created_at', 'updated_at']);
            if ($order->relationLoaded('payments')) {
                $order->payments->each(function ($p) {
                    $p->makeHidden(['created_at', 'updated_at']);
                });
            }

            return response()->json([
                'code'    => 200,
                'success' => true,
                'message' => 'Order status updated successfully!',
                'data'    => $order,
            ], 200);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'code'    => 500,
                'success' => false,
                'message' => 'Failed to update order status.',
                'data'    => [
                    'error' => $e->getMessage(),
                ],
            ], 500);
        }
    }

    /**
     * Public magic-link redeem: signs the order owner in and returns the order id.
     */
    public function access(\Illuminate\Http\Request $request, \App\services\OrderAccessService $access)
    {
        $data = $request->validate([
            'token' => 'required|string|max:80',
        ]);

        $result = $access->redeem($data['token']);

        return response()->json($result['body'], $result['status']);
    }

    // View details of a single order
    public function show($id)
    {
        $user = Auth::user();

        // Fetch the specific order for the logged-in user
        $order = OrderModel::with([
                'items.product',   // make sure relation exists on OrderItemModel
                'items.variant',   // make sure relation exists on OrderItemModel
                'user'
            ])
            ->where('user_id', $user->id)
            ->where('id', $id)
            ->first();

        if (!$order) {
            return response()->json([
                'code'    => 404,
                'success' => false,
                'message' => 'Order not found.',
                'data'    => [],
            ], 404);
        }

        // Transform items list
        $items = $order->items->map(function ($item) {
            return [
                'product_id'    => $item->product_id,
                'product_name'  => optional($item->product)->name,      // change if your column is different
                'variant value' => optional($item->variant)->optionLabel(),
                'variant_id'    => $item->variant_id,
                'quantity'      => $item->quantity,
                'price'         => $item->price,
            ];
        });

        // Transform user (remove gstin and other unwanted stuff)
        $userData = null;
        if ($order->user) {
            $userData = [
                'name'   => $order->user->name,
                'email'  => $order->user->email,
                'mobile' => $order->user->mobile,
                'role'   => $order->user->role,
                // no gstin here 👍
            ];
        }

        // Build final response data (only required fields)
        $data = [
            'id'                => $order->id,
            'invoice_id'        => $order->invoice_id,
            'total_amount'      => $order->total_amount,
            'status'            => $order->status,
            'payment_status'    => $order->payment_status,
            'payment_mode'      => $order->payment_mode,
            'advance_amount'    => $order->advance_amount,
            'balance_amount'    => $order->balance_amount,
            'balance_collected_at' => $order->balance_collected_at,
            'delivery_status'   => $order->delivery_status,
            'shipping_address'  => $order->shipping_address,
            'razorpay_order_id' => $order->razorpay_order_id,
            'shipping_charge'   => $order->shipping_charge,
            'coupon_code'       => $order->coupon_code,
            'discount_amount'   => $order->discount_amount,
            'order_date'        => $order->created_at,
            'items'             => $items,
            'user'              => $userData,
        ];

        return response()->json([
            'code'    => 200,
            'success' => true,
            'message' => 'Order details fetched successfully!',
            'data'    => $data,
        ], 200);
    }

    // delete an order
    public function delete($orderId)
    {
        try {
            DB::beginTransaction();

            // Fetch the order with relations (optional but nice)
            $order = OrderModel::with(['items', 'payments', 'shipments'])->find($orderId);

            // Admins may delete any order; a customer only their own, and never a paid one
            $me = Auth::user();
            $isAdmin = $me && $me->role === 'admin';

            if (!$order || (!$isAdmin && (int) $order->user_id !== (int) optional($me)->id)) {
                DB::rollBack(); // rollback before returning
                return response()->json([
                    'success' => false,
                    'message' => 'Order not found!',
                ], 404);
            }

            if (!$isAdmin && $order->isConfirmedByPayment()) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'A paid order cannot be deleted.',
                ], 403);
            }

            // Delete related order items
            $order->items()->delete();

            // Delete related payments
            $order->payments()->delete();

            // Delete related shipments
            $order->shipments()->delete();

            // Finally delete the order
            $order->delete();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Order, items, payments and shipments deleted successfully!',
            ], 200);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete order.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // for all orders
    public function exportExcel(Request $request)
    {
        $exportRequest = $request->duplicate(null, array_merge($request->all(), [
            'limit' => 5000,
            'offset' => 0,
            'export' => true,
        ]));
        $response = $this->fetchOrders($exportRequest);
        if ($response->getStatusCode() !== 200) {
            return $response;
        }

        $payload = $response->getData(true);
        $records = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        $headers = [
            'Order #',
            'Placed At',
            'Customer Name',
            'Email',
            'Mobile',
            'User Type',
            'Amount (INR)',
            'Order Status',
            'Payment Status',
            'Source',
            'Campaign',
            'Shipment Status',
            'Courier',
            'AWB',
            'Booked At',
            'Courier Ref',
        ];

        $rows = [];
        foreach ($records as $o) {
            $rows[] = [
                (int) ($o['id'] ?? 0),
                ! empty($o['created_at'])
                    ? \Carbon\Carbon::parse($o['created_at'])->timezone(config('app.timezone'))->format('d M Y, h:i A')
                    : '',
                (string) ($o['user']['name'] ?? ''),
                (string) ($o['user']['email'] ?? ''),
                (string) ($o['user']['mobile'] ?? ''),
                (string) ($o['user']['role'] ?? ''),
                (float) ($o['total_amount'] ?? 0),
                (string) ($o['status'] ?? ''),
                (string) ($o['payment_status'] ?? ''),
                (string) ($o['source'] ?? ''),
                (string) ($o['attribution']['utm_campaign'] ?? ''),
                (string) ($o['shipment']['status'] ?? 'pending'),
                (string) ($o['shipment']['courier'] ?? ''),
                (string) ($o['shipment']['awb_no'] ?? ''),
                ! empty($o['shipment']['booked_at'])
                    ? \Carbon\Carbon::parse($o['shipment']['booked_at'])->timezone(config('app.timezone'))->format('d M Y, h:i A')
                    : '',
                (string) ($o['shipment']['courier_reference'] ?? ''),
            ];
        }

        return \App\Support\SimpleXlsx::download(
            'haneri-orders-' . now()->format('Y-m-d') . '.xlsx',
            'Orders',
            $headers,
            $rows
        );
    }

    public function fetchOrders(Request $request)
    {
        try {
            // 1) AuthZ: only admins
            $me = Auth::user();
            if (!$me || $me->role !== 'admin') {
                return response()->json([
                    'code'    => 403,
                    'success' => false,
                    'message' => 'Unauthorized',
                    'data'    => [],
                ], 403);
            }

            // 2) Inputs (with sane defaults / guards)
            $limit  = (int) $request->input('limit', 10);
            $offset = (int) $request->input('offset', 0);
            $maxLimit = $request->boolean('export') ? 5000 : 100;
            $limit  = $limit > 0 ? min($limit, $maxLimit) : 10;
            $offset = $offset >= 0 ? $offset : 0;

            $orderId     = $request->input('order_id');
            $userName    = $request->input('user_name');
            $status      = $request->input('status');              // pending|processing|dispatched|completed|cancelled|refunded
            $payStatus   = $request->input('payment_status');      // pending|paid|failed
            $userType    = strtolower(trim((string) $request->input('user_type', '')));

            // Date filters (single OR range)
            $date       = $request->input('date');                 // "YYYY-MM-DD"
            $dateFromIn = $request->input('date_from');            // "YYYY-MM-DD"
            $dateToIn   = $request->input('date_to');              // "YYYY-MM-DD"

            // Sorting (whitelisted)
            $sortBy  = $request->input('sort_by', 'id');
            $sortDir = strtolower($request->input('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';
            $sortable = ['id','created_at','total_amount','status','payment_status'];
            if (!in_array($sortBy, $sortable, true)) {
                $sortBy = 'id';
            }

            // 3) Build query
            $query = OrderModel::with([
                'user:id,name,email,mobile,role,selected_type,gstin',
                'payments:id,order_id,amount,status,created_at',
                'latestShipment' => function ($q) {
                    $q->select([
                        't_order_shipments.id',
                        't_order_shipments.order_id',
                        't_order_shipments.courier',
                        't_order_shipments.status',
                        't_order_shipments.customer_name',
                        't_order_shipments.customer_phone',
                        't_order_shipments.customer_email',
                        't_order_shipments.awb_no',
                        't_order_shipments.courier_reference',
                        't_order_shipments.booked_at',
                    ]);
                },
            ]);

            // Order ID filter
            if (!is_null($orderId) && $orderId !== '') {
                $query->where('id', (int) $orderId);
            }

            // User name filter
            if (!empty($userName)) {
                $query->whereHas('user', function ($q) use ($userName) {
                    $q->where('name', 'like', '%' . $userName . '%');
                });
            }

            // Status filter
            if (!empty($status)) {
                $query->where('status', $status);
            }

            // Payment status filter
            if (!empty($payStatus)) {
                $query->where('payment_status', $payStatus);
            }

            // User Type filter (customer | architect | dealer)
            if ($userType !== '' && in_array($userType, ['customer','architect','dealer'], true)) {
                $query->whereHas('user', function ($uq) use ($userType) {
                    $uq->whereRaw('LOWER(role) = ?', [$userType]);
                });
            }

            // Date / Range filter (inclusive, with start/end of day)
            if (!empty($dateFromIn) || !empty($dateToIn)) {
                // Range mode
                $start = $dateFromIn ? Carbon::parse($dateFromIn)->startOfDay() : Carbon::minValue();
                $end   = $dateToIn   ? Carbon::parse($dateToIn)->endOfDay()     : Carbon::maxValue();
                $query->whereBetween('created_at', [$start, $end]);
            } elseif (!empty($date)) {
                // Single day filter
                try {
                    $startOfDay = Carbon::createFromFormat('Y-m-d', $date)->startOfDay();
                    $endOfDay   = Carbon::createFromFormat('Y-m-d', $date)->endOfDay();
                    $query->whereBetween('created_at', [$startOfDay, $endOfDay]);
                } catch (\Exception $e) {
                    // fallback if Carbon parse fails
                    $query->whereDate('created_at', $date);
                }
            }


            // 4) Count first (for pagination meta)
            $total = (clone $query)->count();

            // 5) Fetch page
            $orders = $query
                ->orderBy($sortBy, $sortDir)
                ->offset($offset)
                ->limit($limit)
                ->get();

            // 6) Optional shaping (format money to 2 decimals)
            $money = fn ($v) => number_format((float) $v, 2, '.', '');
            $data  = $orders->map(function ($o) use ($money) {

                $sh = $o->latestShipment;
                $shipmentData = ['status' => 'pending']; // default if not eligible

                if ($sh) {
                    $shouldShowDetails =
                        ($sh->status === 'pending')
                        || !empty($sh->awb_no)
                        || !empty($sh->booked_at);

                    if ($shouldShowDetails) {
                        $shipmentData = [
                            'id'             => $sh->id,
                            'order_id'        => $sh->order_id,
                            'status'          => $sh->status,
                            'courier'         => $sh->courier,
                            'customer_name'   => $sh->customer_name,
                            'customer_phone'  => $sh->customer_phone,
                            'customer_email'  => $sh->customer_email,
                            'awb_no'          => $sh->awb_no ?: null,
                            'courier_reference' => $sh->courier_reference ?: null,
                            'booked_at'       => optional($sh->booked_at)->toIso8601String(),
                            'carrier_status'  => $sh->carrier_status,
                            'status_location' => $sh->status_location,
                            'milestones_sent' => $sh->milestones_sent ?? [],
                        ];
                    }
                }

                return [
                    'id'                => $o->id,
                    'total_amount'      => $money($o->total_amount),
                    'status'            => $o->status,
                    'payment_status'    => $o->payment_status,
                    'payment_mode'      => $o->payment_mode,
                    'advance_amount'    => $o->advance_amount,
                    'balance_amount'    => $o->balance_amount,
                    'shipping_address'  => $o->shipping_address,
                    'source'            => $o->source,
                    'attribution'       => $o->attribution,
                    'razorpay_order_id' => $o->razorpay_order_id,
                    'created_at'        => optional($o->created_at)->toIso8601String(),
                    'user'              => $o->relationLoaded('user') && $o->user ? [
                        'id'            => $o->user->id,
                        'name'          => $o->user->name,
                        'email'         => $o->user->email,
                        'mobile'        => $o->user->mobile,
                        'role'          => $o->user->role,
                        'selected_type' => $o->user->selected_type,
                        'gstin'         => $o->user->gstin,
                    ] : null,
                    'payments'          => $o->relationLoaded('payments')
                        ? $o->payments->map(fn($p) => [
                            'id'         => $p->id,
                            'amount'     => $money($p->amount),
                            'status'     => $p->status,
                            'created_at' => optional($p->created_at)->toIso8601String(),
                        ])->values()
                        : [],
                    'shipment'           => $shipmentData,   // ✅ ADD THIS
                ];
            })->values();

            // 7) Meta (pagination + filters echo)
            $meta = [
                'limit'     => $limit,
                'offset'    => $offset,
                'count'     => $data->count(),
                'total'     => $total,
                'has_more'  => ($offset + $limit) < $total,
                'sort_by'   => $sortBy,
                'sort_dir'  => $sortDir,
                'filters'   => [
                    'order_id'       => $orderId,
                    'user_name'      => $userName,
                    'status'         => $status,
                    'payment_status' => $payStatus,
                    'date'           => $date,
                    'date_from'      => $dateFromIn,
                    'date_to'        => $dateToIn,
                    'user_type'      => $userType, 
                ],
            ];

            return response()->json([
                'code'    => 200,
                'success' => true,
                'message' => 'Orders fetched successfully!',
                'meta'    => $meta,
                'data'    => $data,
            ], 200);

        } catch (\Throwable $e) {
            return response()->json([
                'code'    => 500,
                'success' => false,
                'message' => 'Error fetching orders: ' . $e->getMessage(),
                'data'    => [],
            ], 500);
        }
    }
    public function fetchOrderDetails($id)
    {
        $me = Auth::user();
        if (!$me || $me->role !== 'admin') {
            return response()->json([
                'code'    => 403,
                'success' => false,
                'message' => 'Unauthorized',
                'data'    => null,
            ], 403);
        }

        try {
        // Money format helpers
        $money = function ($v) {
            return number_format((float) $v, 2, '.', '');
        };
        $mulMoney = function ($a, $b) use ($money) {
            if (function_exists('bcmul')) {
                $prod = bcmul((string)$a, (string)((int)$b), 2);
                return number_format((float)$prod, 2, '.', '');
            }
            $raw = ((float)$a) * ((int)$b);
            return number_format(round($raw + 1e-8, 2), 2, '.', '');
        };

        // Split gross (inclusive) into base and tax at a rate
        $splitInclusive = function ($gross, $rate = 18) use ($money) {
            $gross = (string)$gross;
            $factor = 1 + ($rate / 100); // e.g. 1.18

            if (function_exists('bcdiv') && function_exists('bcsub')) {
                $base = bcdiv($gross, (string)$factor, 2);          // base = gross / 1.18
                $tax  = bcsub($gross, $base, 2);                    // tax  = gross - base
            } else {
                $g = (float)$gross;
                $b = $g / $factor;
                $t = $g - $b;
                // round to 2 to avoid float tails
                $base = number_format(round($b + 1e-8, 2), 2, '.', '');
                $tax  = number_format(round($t + 1e-8, 2), 2, '.', '');
            }

            return ['base' => $money($base), 'tax' => $money($tax)];
        };

        // Eager-load everything
        $order = OrderModel::with([
            'user' => function ($q) {
                $q->select('id','name','email','mobile','role','selected_type','gstin');
            },
            'items' => function ($iq) {
                $iq->select('id','order_id','product_id','variant_id','quantity','price')
                ->with([
                    'product' => function ($pq) {
                        $pq->select('id','name','slug');
                    },
                    'variant' => function ($vq) {
                        $vq->select(
                            'id',
                            'product_id',
                            'variant_value',
                            'light_option',
                            'regular_price',
                            'weight',
                            'length',
                            'width',
                            'height'
                        );
                    },
                ]);
            },
            'payments' => function ($pq) {
                $pq->select('id','order_id','amount','status','created_at');
            },
            'latestShipment',
            'invoiceFile',
        ])->find($id);

        if (!$order) {
            return response()->json([
                'code' => 404,
                'success' => false,
                'message' => 'Order not found.',
                'data' => null,
            ], 404);
        }

        $invoiceNumber = trim((string) optional($order->invoiceFile)->alt_text);
        $invoiceUrl = null;
        if ($order->invoiceFile && $order->invoiceFile->file_path) {
            $invoiceUrl = asset('storage/' . ltrim((string) $order->invoiceFile->file_path, '/'));
        }

        $items = $order->items->map(function ($it) use ($money, $mulMoney) {
            return [
                'id'         => $it->id,
                'product_id' => $it->product_id,
                'variant_id' => $it->variant_id,
                'quantity'   => (int) $it->quantity,
                'price'      => $money($it->price),
                'subtotal'   => $mulMoney($it->price, $it->quantity),
                'product'    => $it->product ? [
                    'id'   => $it->product->id,
                    'name' => $it->product->name,
                    'slug' => $it->product->slug,
                ] : null,
                'variant'    => $it->variant ? [
                    'id'            => $it->variant->id,
                    'variant_value' => $it->variant->optionLabel(),
                    'regular_price' => $money($it->variant->regular_price),
                    'weight'        => $it->variant->weight !== null ? (float) $it->variant->weight : null,
                    'length'        => $it->variant->length !== null ? (float) $it->variant->length : null,
                    'width'         => $it->variant->width !== null ? (float) $it->variant->width : null,
                    'height'        => $it->variant->height !== null ? (float) $it->variant->height : null,
                ] : null,
            ];
        })->values()->all();

        $itemsSubtotal = 0.0;
        foreach ($items as $item) {
            $itemsSubtotal += (float) $item['subtotal'];
        }
        $itemsSubtotal = round($itemsSubtotal, 2);
        $shippingCharge = round((float) ($order->shipping_charge ?? 0), 2);
        $storedDiscount = round((float) ($order->discount_amount ?? 0), 2);
        $inferredDiscount = max(
            0,
            round($itemsSubtotal + $shippingCharge - (float) $order->total_amount, 2)
        );
        $discountAmount = $storedDiscount > 0 ? $storedDiscount : $inferredDiscount;

        // GST split on merchandise after coupon, with shipping in the taxable base.
        $merchandiseIncl = max(0, round($itemsSubtotal - $discountAmount, 2));
        $baseIncl = max(0, round($merchandiseIncl + $shippingCharge, 2));
        $split = $splitInclusive($baseIncl, 18);

        $shipment = $order->latestShipment;
        // Shape data
        $data = [
            'id'                => $order->id,
            'total_amount'      => $money($order->total_amount), // payable (incl. GST + shipping)
            'items_subtotal'    => $money($itemsSubtotal),
            'total'             => $split['base'],               // taxable value (items − discount + shipping, excl. GST)
            'tax'               => $split['tax'],                // GST on taxable value
            'shipping_charge'   => $money($shippingCharge),
            'discount_amount'   => $money($discountAmount),
            'coupon_code'       => $order->coupon_code,
            'status'            => $order->status,
            'payment_status'    => $order->payment_status,
            'payment_mode'      => $order->payment_mode,
            'advance_amount'    => $order->advance_amount,
            'balance_amount'    => $order->balance_amount,
            'balance_collected_at' => optional($order->balance_collected_at)->toIso8601String(),
            'shipping_address'  => $order->shipping_address,
            'razorpay_order_id' => $order->razorpay_order_id,
            'created_at'        => optional($order->created_at)->toIso8601String(),
            'user'              => $order->user ? [
                'id'            => $order->user->id,
                'name'          => $order->user->name,
                'email'         => $order->user->email,
                'mobile'        => $order->user->mobile,
                'role'          => $order->user->role,
                'selected_type' => $order->user->selected_type,
                'gstin'         => $order->user->gstin,
            ] : null,
            'items'             => $items,
            'payments'          => $order->payments->map(function ($p) use ($money) {
                return [
                    'id'         => $p->id,
                    'amount'     => $money($p->amount),
                    'status'     => $p->status,
                    'created_at' => optional($p->created_at)->toIso8601String(),
                ];
            })->values()->all(),
            'shipment'          => $shipment ? [
                'id'                 => $shipment->id,
                'status'             => $shipment->status,
                'courier'            => $shipment->courier,
                'awb_no'             => $shipment->awb_no,
                'courier_reference'  => $shipment->courier_reference,
                'booked_at'          => optional($shipment->booked_at)->toIso8601String(),
                'carrier_status'     => $shipment->carrier_status,
                'status_location'    => $shipment->status_location,
                'milestones_sent'    => $shipment->milestones_sent ?? [],
                'cancelled_at'       => optional($shipment->cancelled_at)->toIso8601String(),
                'weight'             => $shipment->weight,
                'shipment_length'    => $shipment->shipment_length,
                'shipment_width'     => $shipment->shipment_width,
                'shipment_height'    => $shipment->shipment_height,
                'shipping_mode'      => $shipment->shipping_mode,
                'error_message'      => $shipment->error_message,
                'pickup_pin'         => $shipment->pickup_pin,
                'shipping_pin'       => $shipment->shipping_pin,
            ] : null,
            'invoice'           => ($order->invoice_id || $invoiceUrl) ? [
                'id'     => $order->invoice_id,
                'number' => $invoiceNumber !== '' ? $invoiceNumber : null,
                'url'    => $invoiceUrl,
            ] : null,
        ];

        return response()->json([
            'code'    => 200,
            'success' => true,
            'message' => 'Order details fetched successfully!',
            'data'    => $data,
        ], 200);
        } catch (\Throwable $e) {
            Log::error('fetchOrderDetails failed: '.$e->getMessage(), [
                'order_id' => $id,
            ]);

            return response()->json([
                'code'    => 500,
                'success' => false,
                'message' => 'Unable to load order details.',
                'data'    => null,
            ], 500);
        }
    }

}
