<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\services\ShiprocketService;
use App\services\ShiprocketBookingService;
use App\Models\OrderModel;
use App\Models\OrderShipment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;

class ShiprocketController extends Controller
{
    public function createShipment(Request $request, ShiprocketService $shiprocket)
    {
        // ✅ Make keys "present" always (Shiprocket throws validation.present if missing)
        $request->merge([
            'shipping_is_billing' => $request->input('shipping_is_billing', true),
            'billing_last_name'   => $request->input('billing_last_name', ''),

            // shiprocket requires these
            'length'  => $request->input('length', 10),
            'breadth' => $request->input('breadth', 10),
            'height'  => $request->input('height', 10),
            'weight'  => $request->input('weight', 0.5),
        ]);

        $validator = Validator::make($request->all(), [
            'order_id' => ['required', 'string', 'max:50'],
            'order_date' => ['required', 'date'],
            'billing_customer_name' => ['required', 'string', 'max:255'],

            'billing_last_name' => ['present', 'nullable', 'string', 'max:255'],

            'billing_address' => ['required', 'string', 'max:500'],
            'billing_city' => ['required', 'string', 'max:100'],
            'billing_state' => ['required', 'string', 'max:100'],
            'billing_country' => ['required', 'string', 'max:100'],
            'billing_pincode' => ['required', 'string', 'max:10'],
            'billing_email' => ['required', 'email', 'max:255'],
            'billing_phone' => ['required', 'string', 'max:20'],

            'shipping_is_billing' => ['present', 'boolean'],

            'payment_method' => ['required', 'in:COD,Prepaid'],
            'sub_total' => ['required', 'numeric', 'min:0'],

            'order_items' => ['required', 'array', 'min:1'],
            'order_items.*.name' => ['required', 'string'],
            'order_items.*.sku' => ['required', 'string'],
            'order_items.*.units' => ['required', 'integer', 'min:1'],
            'order_items.*.selling_price' => ['required', 'numeric', 'min:0'],

            // ✅ shiprocket required
            'length'  => ['required','numeric','min:1'],
            'breadth' => ['required','numeric','min:1'],
            'height'  => ['required','numeric','min:1'],
            'weight'  => ['required','numeric','min:0.1'],

            'courier_id' => ['nullable','integer'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'code' => 422,
                'success' => false,
                'message' => 'Validation failed.',
                'data' => $validator->errors(),
            ], 422);
        }

        $payload = $request->all();

        // Must exist in Shiprocket panel
        $payload['pickup_location'] = (string) config('services.shiprocket.pickup_location');

        // ✅ enforce min values (Shiprocket rejects 0 / missing)
        $payload['length']  = max((float)$payload['length'],  1.0);
        $payload['breadth'] = max((float)$payload['breadth'], 1.0);
        $payload['height']  = max((float)$payload['height'],  1.0);
        $payload['weight']  = max((float)$payload['weight'],  0.1);
        $payload['billing_last_name'] = (string)($payload['billing_last_name'] ?? '');

        // 1) Create order
        $created = $shiprocket->createOrderAdhoc($payload);

        $shipmentId = data_get($created, 'shipment_id');
        $orderIdSr  = data_get($created, 'order_id');

        if (!$shipmentId) {
            return response()->json([
                'code' => 500,
                'success' => false,
                'message' => 'Shiprocket order created but shipment_id missing.',
                'data' => $created,
            ], 500);
        }

        // 2) Assign AWB (optionally pass courier_id)
        $courierId = $request->input('courier_id');
        $awbRes = $shiprocket->assignAwb((int)$shipmentId, $courierId ? (int)$courierId : null);

        $awb = data_get($awbRes, 'awb_code') ?? data_get($awbRes, 'awb');

        // 3) Generate Label
        $labelRes = $shiprocket->generateLabel([(int)$shipmentId]);

        return response()->json([
            'code' => 200,
            'success' => true,
            'message' => 'Shipment created in Shiprocket.',
            'data' => [
                'shiprocket_order_id' => $orderIdSr,
                'shipment_id' => (int)$shipmentId,
                'awb' => $awb,
                'created_response' => $created,
                'awb_response' => $awbRes,
                'label_response' => $labelRes,
            ],
        ]);
    }

    public function trackAwb($awb, ShiprocketService $shiprocket)
    {
        $data = $shiprocket->trackByAwb((string)$awb);

        return response()->json([
            'code' => 200,
            'success' => true,
            'message' => 'Tracking fetched.',
            'data' => $data,
        ]);
    }

    // create ship order by order id
    public function book(Request $request, ShiprocketBookingService $booking)
    {
        $data = $request->validate([
            'order_id' => 'required|integer|exists:t_orders,id',
            'pickup_location' => 'nullable|string|max:100',
            'shipping_mode' => 'nullable|in:surface,air',
            'packages' => 'required|array|min:1',
            'packages.*.weight' => 'required|numeric|min:0.1',
            'packages.*.shipment_length' => 'required|numeric|min:1',
            'packages.*.shipment_width' => 'required|numeric|min:1',
            'packages.*.shipment_height' => 'required|numeric|min:1',
            'packages.*.quantity' => 'nullable|integer|min:1',
            'packages.*.products_description' => 'nullable|string|max:255',
            'packages.*.total_amount' => 'nullable|numeric|min:0',
            'pickup_name' => 'nullable|string|max:255',
            'pickup_address' => 'nullable|string|max:500',
            'pickup_pin' => 'nullable|string|max:12',
            'pickup_city' => 'nullable|string|max:100',
            'pickup_state' => 'nullable|string|max:100',
            'pickup_phone' => 'nullable|string|max:20',
        ]);

        $result = $booking->book($data);

        return response()->json($result['body'], $result['status']);
    }

    public function punchOrderById(Request $request, $order_id, ShiprocketService $shiprocket)
    {
        // Optional dimensions from API call
        $request->merge([
            'length'  => $request->input('length', 10),
            'breadth' => $request->input('breadth', 10),
            'height'  => $request->input('height', 10),
            'weight'  => $request->input('weight', 0.5),
            'courier_id' => $request->input('courier_id'),
        ]);

        $v = Validator::make($request->all(), [
            'length'  => ['required','numeric','min:1'],
            'breadth' => ['required','numeric','min:1'],
            'height'  => ['required','numeric','min:1'],
            'weight'  => ['required','numeric','min:0.1'],
            'courier_id' => ['nullable','integer'],
        ]);

        if ($v->fails()) {
            return response()->json([
                'code' => 422,
                'success' => false,
                'message' => 'Validation failed.',
                'data' => $v->errors(),
            ], 422);
        }

        // 1) Fetch order + user + items + product
        $order = OrderModel::with(['user', 'items.product'])
            ->where('id', $order_id)
            ->first();
        if ($order?->isPartCod()) {
            return response()->json([
                'code' => 422,
                'success' => false,
                'message' => ShiprocketBookingService::PART_COD_BLOCKED,
                'data' => [],
            ], 422);
        }

        if (!$order) {
            return response()->json([
                'code' => 404,
                'success' => false,
                'message' => "Order not found for id {$order_id}.",
                'data' => [],
            ], 404);
        }

        if (!$order->user) {
            return response()->json([
                'code' => 404,
                'success' => false,
                'message' => "User not found for this order.",
                'data' => [],
            ], 404);
        }

        if ($order->items->isEmpty()) {
            return response()->json([
                'code' => 422,
                'success' => false,
                'message' => "Order has no items.",
                'data' => [],
            ], 422);
        }
        // ✅ Prevent duplicate Shiprocket shipment creation for same order
        $existing = OrderShipment::where('order_id', $order->id)
            ->where(function ($q) {
                $q->where('courier', 'like', '%Shiprocket%')
                ->orWhere('courier_reference', 'like', '%shiprocket_order_id=%');
            })
            ->whereNotIn('status', ['FAILED', 'CANCELLED'])
            ->latest('id')
            ->first();

        if ($existing) {
            return response()->json([
                'code' => 409,
                'success' => false,
                'message' => 'Shiprocket shipment already created for this order.',
                'data' => [
                    'shipments_table_id' => $existing->id,
                    'awb_no' => $existing->awb_no,
                    'courier_reference' => $existing->courier_reference,
                ],
            ], 409);
        }


        // 2) Parse shipping_address from t_orders.shipping_address
        $shippingRaw = $order->shipping_address;

        // Try JSON first
        $shippingArr = null;
        if (is_string($shippingRaw)) {
            $decoded = json_decode($shippingRaw, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $shippingArr = $decoded;
            }
        }

        // defaults from user table
        $custName  = $order->user->name ?? 'Customer';
        $custEmail = $order->user->email ?? 'test@example.com';
        $custPhone = $order->user->mobile ?? ($order->user->phone ?? '');

        // Variables we must fill
        $address1 = '';
        $address2 = '';
        $city     = '';
        $state    = '';
        $pincode  = '';
        $country  = 'India';
        $phone    = $custPhone;

        // ✅ Case A: shipping stored as JSON
        if (is_array($shippingArr)) {

            $custName = $shippingArr['name'] ?? $custName;
            $phone    = $shippingArr['phone'] ?? $shippingArr['mobile'] ?? $phone;

            $address1 = $shippingArr['address'] ?? $shippingArr['address1'] ?? $shippingArr['line1'] ?? '';
            $address2 = $shippingArr['address2'] ?? $shippingArr['line2'] ?? '';

            $city     = $shippingArr['city'] ?? '';
            $state    = $shippingArr['state'] ?? '';
            $country  = $shippingArr['country'] ?? 'India';
            $pincode  = $shippingArr['pincode'] ?? $shippingArr['pin'] ?? '';

        // ✅ Case B: shipping stored as comma-separated string
        } else {

            $raw = trim((string)$shippingRaw);

            // Example format:
            // Name, Mobile, City, State, Country, Pincode, Address1 (rest...)
            $parts = array_map('trim', explode(',', $raw));
            $parts = array_values(array_filter($parts, fn($x) => $x !== ''));

            if (count($parts) >= 6) {
                $custName = $parts[0] ?? $custName;
                $phone    = $parts[1] ?? $phone;
                $city     = $parts[2] ?? '';
                $state    = $parts[3] ?? '';
                $country  = $parts[4] ?? 'India';
                $pincode  = $parts[5] ?? '';

                // Everything after pincode is address
                $addrParts = array_slice($parts, 6);
                $address1  = trim(implode(', ', $addrParts));

                // fallback if no address given after pincode
                if ($address1 === '') {
                    $address1 = $city; // at least keep something
                }
            } else {
                // fallback: treat whole string as address only
                $address1 = $raw;
            }
        }

        // ✅ Basic cleanup
        $phone = preg_replace('/\D+/', '', (string)$phone); // keep digits only
        $pincode = preg_replace('/\D+/', '', (string)$pincode);

        // ✅ Validate required fields now
        if (trim($address1) === '' || trim($city) === '' || trim($state) === '' || trim($pincode) === '' || trim($phone) === '') {
            return response()->json([
                'code' => 422,
                'success' => false,
                'message' => 'Shipping address is incomplete in t_orders.shipping_address. Required: name, phone, city, state, pincode, address.',
                'data' => [
                    'shipping_address_raw' => $shippingRaw,
                    'parsed' => [
                        'name' => $custName,
                        'phone' => $phone,
                        'address1' => $address1,
                        'city' => $city,
                        'state' => $state,
                        'country' => $country,
                        'pincode' => $pincode,
                    ],
                ],
            ], 422);
        }

        // 3) Build Shiprocket items
        $orderItems = [];
        $subTotal = 0;

        // Coupon discount lives on the order, so scale line prices to what was actually paid.
        $itemsGross = 0.0;
        foreach ($order->items as $it) {
            $itemsGross += (float) ($it->price ?? 0) * max(1, (int) ($it->quantity ?? 1));
        }
        $couponDiscount = (float) ($order->discount_amount ?? 0);
        $discountScale = ($couponDiscount > 0 && $itemsGross > 0)
            ? max(0.0, min(1.0, ($itemsGross - $couponDiscount) / $itemsGross))
            : 1.0;

        foreach ($order->items as $it) {
            $name = $it->product->item_name ?? $it->product->name ?? ('Product ' . $it->product_id);
            $sku  = $it->product->sku ?? $it->product->product_code ?? ('SKU-' . $it->product_id);

            $units = (int) ($it->quantity ?? 1);
            $price = round((float) ($it->price ?? 0) * $discountScale, 2);

            $orderItems[] = [
                'name' => $name,
                'sku' => (string)$sku,
                'units' => $units,
                'selling_price' => $price,
            ];

            $subTotal += ($units * $price);
        }

        // 4) Decide payment method
        // Adjust these conditions as per your DB values
        $paymentMethod = ($order->payment_status === 'paid') ? 'Prepaid' : 'COD';
        $codAmount = ($paymentMethod === 'COD') ? (float)($order->total_amount ?? $subTotal) : 0;

        // 5) Shiprocket payload
        $channelOrderId = $order->id; // If you have so_no, use that instead

        $payload = [
            'order_id' => $channelOrderId,
            'order_date' => $order->created_at ? Carbon::parse($order->created_at)->format('Y-m-d') : now()->format('Y-m-d'),
            'pickup_location' => (string) config('services.shiprocket.pickup_location'),

            'billing_customer_name' => $custName,
            'billing_last_name' => '',

            'billing_address' => $address1,
            'billing_address_2' => $address2,
            'billing_city' => $city,
            'billing_state' => $state,
            'billing_country' => $country,
            'billing_pincode' => (string)$pincode,
            'billing_email' => $custEmail,
            'billing_phone' => (string)$phone,

            'shipping_is_billing' => true,

            'payment_method' => $paymentMethod,
            'sub_total' => round($subTotal, 2),
            'order_items' => $orderItems,

            'length'  => (float)$request->input('length'),
            'breadth' => (float)$request->input('breadth'),
            'height'  => (float)$request->input('height'),
            'weight'  => (float)$request->input('weight'),
        ];

        $courierId = $request->input('courier_id');

        DB::beginTransaction();
        try {
            // 6) Create order on Shiprocket
            $created = $shiprocket->createOrderAdhoc($payload);
            $srStatus = strtoupper((string) data_get($created, 'status', 'NEW'));

            // Map Shiprocket status -> your DB allowed statuses
            $mappedStatus = match ($srStatus) {
                'NEW' => 'booked',              // ✅ punch success = booked
                'CANCELED', 'CANCELLED' => 'cancelled',
                'DELIVERED' => 'delivered',
                'IN TRANSIT', 'IN_TRANSIT' => 'in_transit',
                default => 'booked',
            };
            $shipmentId = data_get($created, 'shipment_id');
            $shiprocketOrderId = data_get($created, 'order_id');

            if (!$shipmentId) {
                DB::rollBack();
                return response()->json([
                    'code' => 500,
                    'success' => false,
                    'message' => 'Shiprocket created response but shipment_id missing.',
                    'data' => $created,
                ], 500);
            }

            // 7) Assign AWB
            $awbRes = $shiprocket->assignAwb((int)$shipmentId, $courierId ? (int)$courierId : null);

            // ✅ Correct AWB extraction (your response structure)
            $awb = data_get($awbRes, 'response.data.awb_code') ?? data_get($awbRes, 'awb_code') ?? null;
            $courierName = data_get($awbRes, 'response.data.courier_name') ?? null;
            $courierCompanyId = data_get($awbRes, 'response.data.courier_company_id') ?? null;

            // 8) Generate Label
            $labelRes = $shiprocket->generateLabel([(int)$shipmentId]);
            $labelUrl = data_get($labelRes, 'label_url');

            // 9) Save into t_order_shipments
            $shippedBy = data_get($awbRes, 'response.data.shipped_by', []);
            $shipmentRow = OrderShipment::create([
                'order_id' => $order->id,
                'user_id'  => $order->user_id,

                'courier' => $courierName ?: 'Shiprocket',
                'status' => $mappedStatus,

                'customer_name'  => $custName,
                'customer_phone' => (string)$phone,
                'customer_email' => $custEmail,

                'shipping_address' => trim($address1 . ' ' . $address2),
                'shipping_pin'   => (string)$pincode,
                'shipping_city'  => (string)$city,
                'shipping_state' => (string)$state,

                'payment_mode' => $paymentMethod,
                'total_amount' => (float)($order->total_amount ?? $subTotal),
                'cod_amount'   => (float)$codAmount,

                'quantity' => (int) $order->items->sum('quantity'),
                'weight'   => (float)$request->input('weight'),

                'products_description' => collect($orderItems)->pluck('name')->implode(', '),

                // Store Shiprocket ids in courier_reference
                'courier_reference' => 'shiprocket_order_id=' . $shiprocketOrderId . ', shipment_id=' . $shipmentId,

                'awb_no' => $awb,

                // Save dimension columns you already have
                'shipment_length' => (float)$request->input('length'),
                'shipment_width'  => (float)$request->input('breadth'),
                'shipment_height' => (float)$request->input('height'),

                // seller/pickup details from Shiprocket response
                'seller_name'    => data_get($shippedBy, 'shipper_company_name'),
                'seller_address' => trim((string)data_get($shippedBy, 'shipper_address_1') . ' ' . (string)data_get($shippedBy, 'shipper_address_2')),
                'seller_invoice' => data_get($awbRes, 'response.data.invoice_no'),

                'pickup_name'    => data_get($shippedBy, 'shipper_company_name'),
                'pickup_address' => trim((string)data_get($shippedBy, 'shipper_address_1') . ' ' . (string)data_get($shippedBy, 'shipper_address_2')),
                'pickup_pin'     => (string)data_get($shippedBy, 'shipper_postcode'),
                'pickup_city'    => (string)data_get($shippedBy, 'shipper_city'),
                'pickup_state'   => (string)data_get($shippedBy, 'shipper_state'),
                'pickup_phone'   => (string)data_get($shippedBy, 'shipper_phone'),

                // return (RTO) details
                'return_address' => trim((string)data_get($shippedBy, 'rto_address_1') . ' ' . (string)data_get($shippedBy, 'rto_address_2')),
                'return_pin'     => (string)data_get($shippedBy, 'rto_postcode'),
                'return_city'    => (string)data_get($shippedBy, 'rto_city'),
                'return_state'   => (string)data_get($shippedBy, 'rto_state'),
                'return_phone'   => (string)data_get($shippedBy, 'rto_phone'),
                'return_country' => (string)data_get($shippedBy, 'rto_country'),

                'request_payload'  => $payload,
                'response_payload' => [
                    'created_response' => $created,
                    'awb_response'     => $awbRes,
                    'label_response'   => $labelRes,
                ],

                'error_message' => null,
                'booked_at' => now(),
            ]);

            DB::commit();

            return response()->json([
                'code' => 200,
                'success' => true,
                'message' => 'Order punched to Shiprocket and shipment saved.',
                'data' => [
                    'order_id' => $order->id,
                    'shipments_table_id' => $shipmentRow->id,
                    'shiprocket_order_id' => $shiprocketOrderId,
                    'shiprocket_shipment_id' => (int)$shipmentId,
                    'awb' => $awb,
                    'label_url' => $labelUrl,
                ],
            ]);

        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('Shiprocket punchOrderById failed', [
                'order_id' => $order_id,
                'error' => $e->getMessage(),
            ]);

            // Save failed attempt (optional)
            try {
                OrderShipment::create([
                    'order_id' => $order->id,
                    'user_id'  => $order->user_id,
                    'courier' => 'Shiprocket',
                    'status'  => 'FAILED',
                    'customer_name' => $order->user->name ?? '',
                    'customer_phone' => $order->user->mobile ?? '',
                    'customer_email' => $order->user->email ?? '',
                    'shipping_address' => is_string($order->shipping_address) ? $order->shipping_address : json_encode($order->shipping_address),
                    'request_payload' => $payload ?? [],
                    'response_payload' => [],
                    'error_message' => $e->getMessage(),
                    'booked_at' => now(),
                ]);
            } catch (\Throwable $ignore) {}

            return response()->json([
                'code' => 500,
                'success' => false,
                'message' => 'Shiprocket punch failed.',
                'data' => [
                    'error' => $e->getMessage(),
                ],
            ], 500);
        }
    }

    public function punchByPayload(Request $request, ShiprocketService $shiprocket)
    {
        $v = Validator::make($request->all(), [
            'order_id' => ['required', 'integer', 'exists:t_orders,id'],
            'payload' => ['required', 'array'],
            'payload.shipping_mode'  => ['nullable', 'in:air,surface'],
            'payload.service_level'  => ['nullable', 'in:normal,express'],

            'payload.customer_name' => ['required', 'string', 'max:255'],
            'payload.customer_address' => ['required', 'string', 'max:500'],
            'payload.pin' => ['required', 'string', 'max:10'],
            'payload.city' => ['required', 'string', 'max:100'],
            'payload.state' => ['required', 'string', 'max:100'],
            'payload.phone' => ['required', 'string', 'max:20'],

            'payload.order_no' => ['nullable', 'string', 'max:50'],
            'payload.payment_mode' => ['required', 'in:Prepaid,COD'],
            'payload.total_amount' => ['required', 'numeric', 'min:0'],
            'payload.cod_amount' => ['required', 'numeric', 'min:0'],

            'payload.products_description' => ['required', 'string', 'max:500'],
            'payload.quantity' => ['required', 'integer', 'min:1'],
            'payload.weight' => ['required', 'numeric', 'min:0.1'],

            'payload.order_date' => ['required', 'date'],

            'payload.shipment_length' => ['required', 'numeric', 'min:1'],
            'payload.shipment_width'  => ['required', 'numeric', 'min:1'],
            'payload.shipment_height' => ['required', 'numeric', 'min:1'],

            // Optional extras you send
            'payload.seller_name' => ['nullable', 'string', 'max:255'],
            'payload.seller_address' => ['nullable', 'string', 'max:500'],
            'payload.seller_invoice' => ['nullable', 'string', 'max:100'],

            
            'payload.pickup_name' => ['nullable', 'string', 'max:255'],
            'payload.pickup_address' => ['nullable', 'string', 'max:500'],
            'payload.pickup_pin' => ['nullable'],
            'payload.pickup_city' => ['nullable', 'string', 'max:100'],
            'payload.pickup_state' => ['nullable', 'string', 'max:100'],
            'payload.pickup_phone' => ['nullable', 'string', 'max:20'],

            'payload.return_pin' => ['nullable'],
            'payload.return_city' => ['nullable', 'string', 'max:100'],
            'payload.return_state' => ['nullable', 'string', 'max:100'],
            'payload.return_phone' => ['nullable', 'string', 'max:20'],
            'payload.return_address' => ['nullable', 'string', 'max:500'],
            'payload.return_country' => ['nullable', 'string', 'max:100'],
            'payload.address_type' => ['nullable', 'in:home,work'],

            // Optional: choose courier
            'courier_id' => ['nullable', 'integer'],
        ]);

        if ($v->fails()) {
            return response()->json([
                'code' => 422,
                'success' => false,
                'message' => 'Validation failed.',
                'data' => $v->errors(),
            ], 422);
        }

        $orderId = (int) $request->input('order_id');
        $p = $request->input('payload');
        // ✅ force same order_no across system
        $p['order_no'] = (string) $orderId;

        // ✅ normalize shipping_mode + service_level
        $shippingMode = strtolower(trim($p['shipping_mode'] ?? 'surface')); // air/surface
        $serviceLevel = strtolower(trim($p['service_level'] ?? 'normal'));  // normal/express

        // Keep DB consistent like Delhivery (Surface/Express)
        $p['shipping_mode']  = ($shippingMode === 'air') ? 'Express' : 'Surface';
        $p['service_level']  = ($serviceLevel === 'express') ? 'express' : 'normal';
        $p['address_type'] = strtolower(trim($p['address_type'] ?? 'home'));

        // fetch order just to get user_id
        $order = OrderModel::with('user')->findOrFail($orderId);
        if ($order->isPartCod()) {
            return response()->json([
                'code' => 422,
                'success' => false,
                'message' => ShiprocketBookingService::PART_COD_BLOCKED,
                'data' => [],
            ], 422);
        }

        // prevent duplicate shiprocket shipment
        $existing = OrderShipment::where('order_id', $orderId)
            ->where(function ($q) {
                $q->where('courier', 'like', '%Shiprocket%')
                ->orWhere('courier_reference', 'like', '%shiprocket_order_id=%');
            })
            ->whereNotIn('status', ['failed', 'cancelled'])
            ->latest('id')
            ->first();

        if ($existing) {
            return response()->json([
                'code' => 409,
                'success' => false,
                'message' => 'Shiprocket shipment already created for this order.',
                'data' => [
                    'shipments_table_id' => $existing->id,
                    'awb_no' => $existing->awb_no,
                    'courier_reference' => $existing->courier_reference,
                ],
            ], 409);
        }

        // Build Shiprocket order_items from your products_description + quantity
        // (Shiprocket requires sku + name + units + selling_price)
        $itemName = trim((string) ($p['products_description'] ?? 'Item'));
        $units = (int) ($p['quantity'] ?? 1);
        $totalAmount = (float) ($p['total_amount'] ?? 0);
        $unitPrice = $units > 0 ? round($totalAmount / $units, 2) : $totalAmount;

        $orderItems = [
            [
                'name' => $itemName,
                'sku' => 'SKU-' . $orderId,
                'units' => $units,
                'selling_price' => $unitPrice,
            ]
        ];

        // Shiprocket payload
        $shiprocketPayload = [
            'order_id' => (string) $p['order_no'], // your channel order number
            'order_date' => (string) $p['order_date'],
            'pickup_location' => (string) config('services.shiprocket.pickup_location'),

            'billing_customer_name' => (string) $p['customer_name'],
            'billing_last_name' => '',

            'billing_address' => (string) $p['customer_address'],
            'billing_address_2' => '',
            'billing_city' => (string) $p['city'],
            'billing_state' => (string) $p['state'],
            'billing_country' => 'India',
            'billing_pincode' => (string) $p['pin'],
            'billing_email' => $order->user->email ?? 'test@example.com',
            'billing_phone' => preg_replace('/\D+/', '', (string) $p['phone']),

            'shipping_is_billing' => true,

            'payment_method' => (string) $p['payment_mode'],
            'sub_total' => round((float) $p['total_amount'], 2),
            'order_items' => $orderItems,

            'length'  => (float) $p['shipment_length'],
            'breadth' => (float) $p['shipment_width'],
            'height'  => (float) $p['shipment_height'],
            'weight'  => (float) $p['weight'],
        ];

        $courierId = $request->input('courier_id');

        DB::beginTransaction();
        try {
            // 1) Create on shiprocket
            $created = $shiprocket->createOrderAdhoc($shiprocketPayload);

            $shipmentId = data_get($created, 'shipment_id');
            $shiprocketOrderId = data_get($created, 'order_id');

            if (!$shipmentId) {
                DB::rollBack();
                return response()->json([
                    'code' => 500,
                    'success' => false,
                    'message' => 'Shiprocket created response but shipment_id missing.',
                    'data' => $created,
                ], 500);
            }

            // Map status for DB
            $srStatus = strtoupper((string) data_get($created, 'status', 'NEW'));
            $mappedStatus = match ($srStatus) {
                'NEW' => 'booked',
                'CANCELED', 'CANCELLED' => 'cancelled',
                'DELIVERED' => 'delivered',
                'IN TRANSIT', 'IN_TRANSIT' => 'in_transit',
                default => 'booked',
            };

            // 2) Assign AWB
            $awbRes = $shiprocket->assignAwb((int)$shipmentId, $courierId ? (int)$courierId : null);
            $awbAssignStatus = (int) data_get($awbRes, 'awb_assign_status', 0);

            $awb = data_get($awbRes, 'response.data.awb_code') ?? null;
            $courierName = data_get($awbRes, 'response.data.courier_name') ?? null;

            // if AWB fails, keep it pending (optional but recommended)
            if ($awbAssignStatus !== 1) {
                $mappedStatus = 'pending';
            }

            // 3) Label (will be null if AWB not assigned)
            $labelRes = $shiprocket->generateLabel([(int)$shipmentId]);
            $labelUrl = data_get($labelRes, 'label_url');

            // 4) Save shipment row
            $shipmentRow = OrderShipment::create([
                'order_id' => $orderId,
                'user_id'  => $order->user_id,

                'courier' => $courierName ? ('Shiprocket - ' . $courierName) : 'Shiprocket',
                'status' => $mappedStatus,

                'customer_name' => (string) $p['customer_name'],
                'customer_phone' => preg_replace('/\D+/', '', (string) $p['phone']),
                'customer_email' => $order->user->email ?? null,

                'shipping_address' => (string) $p['customer_address'],
                'shipping_pin' => (string) $p['pin'],
                'shipping_city' => (string) $p['city'],
                'shipping_state' => (string) $p['state'],

                'payment_mode' => (string) $p['payment_mode'],
                'total_amount' => (float) $p['total_amount'],
                'cod_amount' => (float) $p['cod_amount'],

                'quantity' => (int) $p['quantity'],
                'weight' => (float) $p['weight'],
                'products_description' => (string) $p['products_description'],

                'shipment_length' => (float) $p['shipment_length'],
                'shipment_width'  => (float) $p['shipment_width'],
                'shipment_height' => (float) $p['shipment_height'],
                'shipping_mode' => $p['shipping_mode'] ?? null,
                'service_level' => $p['service_level'] ?? null,
                'address_type' => $p['address_type'],

                'seller_name' => $p['seller_name'] ?? null,
                'seller_address' => $p['seller_address'] ?? null,
                'seller_invoice' => $p['seller_invoice'] ?? null,

                'pickup_name' => $p['pickup_name'] ?? null,
                'pickup_address' => $p['pickup_address'] ?? null,
                'pickup_pin' => isset($p['pickup_pin']) ? (string)$p['pickup_pin'] : null,
                'pickup_city' => $p['pickup_city'] ?? null,
                'pickup_state' => $p['pickup_state'] ?? null,
                'pickup_phone' => isset($p['pickup_phone']) ? (string)$p['pickup_phone'] : null,

                'return_pin' => isset($p['return_pin']) ? (string)$p['return_pin'] : null,
                'return_city' => $p['return_city'] ?? null,
                'return_state' => $p['return_state'] ?? null,
                'return_phone' => isset($p['return_phone']) ? (string)$p['return_phone'] : null,
                'return_address' => $p['return_address'] ?? null,
                'return_country' => $p['return_country'] ?? 'India',

                'courier_reference' => 'shiprocket_order_id=' . $shiprocketOrderId . ', shipment_id=' . $shipmentId,
                'awb_no' => $awb,

                'request_payload' => [
                    'input_payload' => $p,
                    'shiprocket_payload' => $shiprocketPayload,
                ],
                'response_payload' => [
                    'created_response' => $created,
                    'awb_response' => $awbRes,
                    'label_response' => $labelRes,
                ],

                'error_message' => null,
                'booked_at' => now(),
            ]);

            DB::commit();

            return response()->json([
                'code' => 200,
                'success' => true,
                'message' => 'Payload punched to Shiprocket and shipment saved.',
                'data' => [
                    'order_id' => $orderId,
                    'shipments_table_id' => $shipmentRow->id,
                    'shiprocket_order_id' => $shiprocketOrderId,
                    'shiprocket_shipment_id' => (int)$shipmentId,
                    'awb' => $awb,
                    'label_url' => $labelUrl,
                    'status' => $mappedStatus,
                ],
            ]);

        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'code' => 500,
                'success' => false,
                'message' => 'Shiprocket punch failed.',
                'data' => [
                    'error' => $e->getMessage(),
                ],
            ], 500);
        }
    }

    // Cancel order by order_id or shiprocket_order_id
    public function cancelOrder(Request $request, ShiprocketService $shiprocket)
    {
        $v = Validator::make($request->all(), [
            // ✅ user must pass at least one
            'shiprocket_order_id' => ['nullable','integer','required_without:order_id'],
            'order_id'            => ['nullable','integer','exists:t_orders,id','required_without:shiprocket_order_id'],
        ]);

        if ($v->fails()) {
            return response()->json([
                'code'    => 422,
                'success' => false,
                'message' => 'Validation failed.',
                'data'    => $v->errors(),
            ], 422);
        }

        $srOrderId = $request->input('shiprocket_order_id');
        $shipmentRow = null;

        // ✅ If local order_id is sent, find shiprocket_order_id from DB
        if (!$srOrderId) {
            $orderId = (int) $request->input('order_id');

            $shipmentRow = OrderShipment::where('order_id', $orderId)
                ->where(function ($query) {
                    $query->where('courier_reference', 'like', '%shiprocket_order_id=%')
                        ->orWhere('courier', 'like', '%Shiprocket%');
                })
                ->whereNotIn('status', ['failed', 'cancelled', 'FAILED', 'CANCELLED', 'canceled'])
                ->latest('id')
                ->first();

            if (!$shipmentRow) {
                return response()->json([
                    'code'    => 404,
                    'success' => false,
                    'message' => 'No Shiprocket shipment found for this order_id.',
                    'data'    => [],
                ], 404);
            }

            // ✅ Prefer saved response_payload.created_response.order_id
            $srOrderId = data_get($shipmentRow->response_payload, 'created_response.order_id');

            // ✅ fallback: parse from courier_reference
            if (!$srOrderId && $shipmentRow->courier_reference) {
                if (preg_match('/shiprocket_order_id\s*=\s*(\d+)/i', $shipmentRow->courier_reference, $m)) {
                    $srOrderId = (int) $m[1];
                }
            }
        }

        $isCargo = str_contains(strtolower((string) ($shipmentRow?->courier ?? '')), 'cargo');
        if (!$srOrderId && !$isCargo) {
            return response()->json([
                'code'    => 422,
                'success' => false,
                'message' => 'Shiprocket order id not found. Pass shiprocket_order_id explicitly.',
                'data'    => [],
            ], 422);
        }

        DB::beginTransaction();
        try {
            if ($isCargo) {
                $creds = $shiprocket->credentials();
                $cancelRes = app(ShiprocketBookingService::class)->cargoPost($creds, 'shipment/cancel/', [
                    'awb' => (string) ($shipmentRow->awb_no ?? ''),
                    'client_order_id' => (string) ($shipmentRow->courier_reference ?? ''),
                ]);
            } else {
                $cancelRes = $shiprocket->cancelOrders([(int) $srOrderId]);
            }

            // ✅ Update local DB row if found
            if ($shipmentRow) {
                $oldPayload = is_array($shipmentRow->response_payload) ? $shipmentRow->response_payload : [];

                $shipmentRow->update([
                    'status'         => 'cancelled',
                    'cancelled_at'   => now(),
                    'response_payload' => array_merge($oldPayload, [
                        'cancel_response' => $cancelRes,
                    ]),
                ]);
            } else {
                // ✅ If user passed shiprocket_order_id only, still try updating last row
                $row = OrderShipment::where('courier_reference', 'like', '%shiprocket_order_id='.(int)$srOrderId.'%')
                    ->latest('id')
                    ->first();

                if ($row) {
                    $oldPayload = is_array($row->response_payload) ? $row->response_payload : [];

                    $row->update([
                        'status'         => 'cancelled',
                        'cancelled_at'   => now(),
                        'response_payload' => array_merge($oldPayload, [
                            'cancel_response' => $cancelRes,
                        ]),
                    ]);
                }
            }

            DB::commit();

            return response()->json([
                'code'    => 200,
                'success' => true,
                'message' => 'Shiprocket order cancel request submitted.',
                'data'    => [
                    'shiprocket_order_id' => (int) $srOrderId,
                    'cancel_response'     => $cancelRes,
                ],
            ]);

        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'code'    => 500,
                'success' => false,
                'message' => 'Cancel failed.',
                'data'    => [
                    'error' => $e->getMessage(),
                ],
            ], 500);
        }
    }

    // Get shipping Cost
    public function getShippingRates(Request $request, ShiprocketService $shiprocket)
    {
        // ✅ SAME payload style as Delhivery
        $v = Validator::make($request->all(), [
            'through' => 'required|in:order,simple',

            // when through = order
            'order_id' => 'required_if:through,order|integer|exists:t_orders,id',

            // when through = simple
            'origin_pin'      => 'required_if:through,simple|digits_between:4,10',
            'destination_pin' => 'required_if:through,simple|digits_between:4,10',
            'weight'          => 'required_if:through,simple|numeric|min:0.1',
        ]);

        if ($v->fails()) {
            return response()->json([
                'code'    => 422,
                'success' => false,
                'message' => 'Validation failed.',
                'data'    => $v->errors(),
            ], 422);
        }

        $through = (string) $request->input('through');

        // =========================
        // Resolve pickup/delivery + weight
        // =========================
        if ($through === 'order') {
            $orderId = (int) $request->input('order_id');

            $shipment = OrderShipment::where('order_id', $orderId)->orderByDesc('id')->first();

            if (!$shipment) {
                return response()->json([
                    'code'    => 404,
                    'success' => false,
                    'message' => 'No shipment record found for this order.',
                    'data'    => [],
                ], 404);
            }

            $originPin      = (string) ($shipment->pickup_pin ?? '');
            $destinationPin = (string) ($shipment->shipping_pin ?? '');
            $weight         = (float) ($shipment->weight ?? 1); // assume KG in your DB
        } else {
            $originPin      = (string) $request->input('origin_pin');
            $destinationPin = (string) $request->input('destination_pin');
            $weight         = (float) $request->input('weight'); // KG
        }

        if ($originPin === '' || $destinationPin === '') {
            return response()->json([
                'code'    => 422,
                'success' => false,
                'message' => 'Origin pin / Destination pin missing.',
                'data'    => [],
            ], 422);
        }

        // ✅ Shiprocket expects COD as 0/1. You want prepaid always => cod=0
        $baseParams = [
            'pickup_postcode'   => $originPin,
            'delivery_postcode' => $destinationPin,
            'cod'               => 0,
            'weight'            => $weight,
        ];

        // =========================
        // Build 4 blocks
        // =========================
        $air     = $this->shiprocketModeBlock($shiprocket, $baseParams, 'Air');
        $surface = $this->shiprocketModeBlock($shiprocket, $baseParams, 'Surface');

        $shippings = [
            'air' => [
                'normal'  => $air['normal'],
                'express' => $air['express'],
            ],
            'surface' => [
                'normal'  => $surface['normal'],
                'express' => $surface['express'],
            ],
        ];

        $anyOk = $shippings['air']['normal']['ok']
            || $shippings['air']['express']['ok']
            || $shippings['surface']['normal']['ok']
            || $shippings['surface']['express']['ok'];

        if (!$anyOk) {
            return response()->json([
                'code'    => 200,
                'success' => true,
                'message' => 'No couriers returned for this lane.',
                'through' => $through,
                'data'    => [
                    'shippings' => $shippings,
                ],
            ]);
        }

        return response()->json([
            'code'    => 200,
            'success' => true,
            'message' => 'Shipping rates fetched successfully.',
            'through' => $through,
            'data'    => [
                'shippings' => $shippings,
            ],
        ]);
    }
    private function shiprocketModeBlock(ShiprocketService $shiprocket, array $baseParams, string $modeTitle): array
    {
        try {
            $params = $baseParams;
            $params['mode'] = $modeTitle; // 'Air' or 'Surface'

            $res = $shiprocket->getCourierRates($params);

            $couriers = data_get($res, 'data.available_courier_companies', []);
            if (!is_array($couriers)) $couriers = [];

            // map -> keep minimal fields
            $list = array_values(array_map(function ($c) {
                return [
                    'courier_company_id'      => data_get($c, 'courier_company_id'),
                    'courier_name'            => (string) data_get($c, 'courier_name', ''),
                    'rate'                    => (float) data_get($c, 'rate', 0),
                    'estimated_delivery_days' => (int) data_get($c, 'estimated_delivery_days', 0),
                    'etd'                     => data_get($c, 'etd'),
                    'rating'                  => (float) data_get($c, 'rating', 0),
                    'mode'                    => ((int) data_get($c, 'mode', 0) === 1) ? 'Air' : 'Surface',
                ];
            }, $couriers));

            // if Shiprocket already filtered by mode param, this is optional — still safe:
            $list = array_values(array_filter($list, fn($c) => ($c['mode'] ?? '') === $modeTitle));

            if (count($list) === 0) {
                return [
                    'normal'  => ['ok' => false, 'summary' => [], 'error' => 'No couriers returned.'],
                    'express' => ['ok' => false, 'summary' => [], 'error' => 'No couriers returned.'],
                ];
            }

            // Sort by fastest (days asc), then cheapest (rate asc)
            usort($list, function ($a, $b) {
                $da = (int) ($a['estimated_delivery_days'] ?: 9999);
                $db = (int) ($b['estimated_delivery_days'] ?: 9999);
                if ($da !== $db) return $da <=> $db;

                $ra = (float) ($a['rate'] ?: 999999);
                $rb = (float) ($b['rate'] ?: 999999);
                return $ra <=> $rb;
            });

            // NORMAL = fastest overall
            $normalCourier = $list[0];

            // EXPRESS = fastest among “express-like” couriers, else 2nd fastest, else normal
            $expressCandidates = array_values(array_filter($list, function ($c) {
                $name = strtolower((string) ($c['courier_name'] ?? ''));
                return str_contains($name, 'express')
                    || str_contains($name, 'priority')
                    || str_contains($name, 'premium')
                    || str_contains($name, 'air'); // optional heuristic
            }));

            if (count($expressCandidates) > 0) {
                // candidates already in same sort order? not necessarily
                usort($expressCandidates, function ($a, $b) {
                    $da = (int) ($a['estimated_delivery_days'] ?: 9999);
                    $db = (int) ($b['estimated_delivery_days'] ?: 9999);
                    if ($da !== $db) return $da <=> $db;
                    return ((float)$a['rate']) <=> ((float)$b['rate']);
                });
                $expressCourier = $expressCandidates[0];
            } else {
                $expressCourier = $list[1] ?? $normalCourier;
            }

            return [
                'normal' => [
                    'ok'      => true,
                    'summary' => $this->shiprocketSummary($normalCourier, $modeTitle),
                ],
                'express' => [
                    'ok'      => true,
                    'summary' => $this->shiprocketSummary($expressCourier, $modeTitle),
                ],
            ];
        } catch (\Throwable $e) {
            return [
                'normal'  => ['ok' => false, 'summary' => [], 'error' => $e->getMessage()],
                'express' => ['ok' => false, 'summary' => [], 'error' => $e->getMessage()],
            ];
        }
    }
    private function shiprocketSummary(array $c, string $modeTitle): array
    {
        return [
            // keep same key name style as Delhivery
            'total_amount'  => round((float) ($c['rate'] ?? 0), 2),
            'eta_days'      => (int) ($c['estimated_delivery_days'] ?? 0) ?: null,
            'etd'           => $c['etd'] ?? null,

            // useful extras (optional)
            'courier_name'  => $c['courier_name'] ?? null,
            'courier_id'    => $c['courier_company_id'] ?? null,
            'rating'        => isset($c['rating']) ? round((float)$c['rating'], 1) : null,
            'mode'          => $modeTitle,
        ];
    }

    public function getTat(Request $request, ShiprocketService $shiprocket)
    {
        $v = Validator::make($request->all(), [
            'pickup_postcode'   => ['required','digits_between:4,10'],
            'delivery_postcode' => ['required','digits_between:4,10'],
            'cod'               => ['required','in:0,1'],
            'weight'            => ['required','numeric','min:0.1'],
            'mode'              => ['nullable','string'],
        ]);

        if ($v->fails()) {
            return response()->json([
                'code' => 422,
                'success' => false,
                'message' => 'Validation failed.',
                'data' => $v->errors(),
            ], 422);
        }

        $params = [
            'pickup_postcode'   => (string) $request->pickup_postcode,
            'delivery_postcode' => (string) $request->delivery_postcode,
            'cod'               => (int) $request->cod,
            'weight'            => (float) $request->weight,
        ];

        if ($request->filled('mode')) {
            $m = strtolower(trim((string)$request->mode));
            $params['mode'] = ($m === 'air') ? 'Air' : 'Surface';
        }

        try {
            $res = $shiprocket->getTatRates($params);

            $couriers = data_get($res, 'data.available_courier_companies', []);
            if (!is_array($couriers)) $couriers = [];

            if (count($couriers) === 0) {
                return response()->json([
                    'code' => 200,
                    'success' => true,
                    'message' => 'No couriers returned for this lane.',
                    'data' => [
                        'input' => $params,
                        'tat_list' => [],
                    ],
                ]);
            }

            // keep only tat fields
            $tatList = array_values(array_map(function ($c) {
                return [
                    'courier_company_id'      => data_get($c, 'courier_company_id'),
                    'courier_name'            => data_get($c, 'courier_name'),
                    'estimated_delivery_days' => (int) data_get($c, 'estimated_delivery_days', 0),
                    'etd'                     => data_get($c, 'etd'),
                    'pickup_availability'     => (int) data_get($c, 'pickup_availability', 0),
                    'rate'                    => (float) data_get($c, 'rate', 0),
                ];
            }, $couriers));

            // fastest tat = lowest days
            $fastest = null;
            foreach ($tatList as $t) {
                $days = (int) ($t['estimated_delivery_days'] ?? 0);
                if ($days <= 0) continue;

                if ($fastest === null || $days < (int) $fastest['estimated_delivery_days']) {
                    $fastest = $t;
                }
            }

            return response()->json([
                'code' => 200,
                'success' => true,
                'message' => 'TAT fetched successfully.',
                'data' => [
                    'input' => $params,
                    'fastest' => $fastest,
                    'tat_list' => $tatList,
                ],
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'code' => 500,
                'success' => false,
                'message' => 'Failed to fetch Shiprocket TAT.',
                'data' => ['error' => $e->getMessage()],
            ], 500);
        }
    }

    // Track Shipment
    public function trackShipment(Request $request, ShiprocketService $shiprocket)
    {
        $v = Validator::make($request->all(), [
            // pass any one:
            'awb'         => ['nullable','string','max:50'],
            'shipment_id' => ['nullable','integer'],
            'order_id'    => ['nullable','integer','exists:t_orders,id'],

            // optional: return raw full response
            'debug'       => ['nullable','in:0,1'],
        ]);

        if ($v->fails()) {
            return response()->json([
                'code' => 422,
                'success' => false,
                'message' => 'Validation failed.',
                'data' => $v->errors(),
            ], 422);
        }

        if (!$request->filled('awb') && !$request->filled('shipment_id') && !$request->filled('order_id')) {
            return response()->json([
                'code' => 422,
                'success' => false,
                'message' => 'Pass awb OR shipment_id OR order_id.',
                'data' => [],
            ], 422);
        }

        $awb = $request->filled('awb') ? trim((string)$request->awb) : null;
        $shipmentId = $request->filled('shipment_id') ? (int)$request->shipment_id : null;

        // If order_id given → auto find awb/shipment_id from t_order_shipments
        if ($request->filled('order_id') && (!$awb && !$shipmentId)) {
            $row = OrderShipment::where('order_id', (int)$request->order_id)
                ->latest('id')
                ->first();

            if (!$row) {
                return response()->json([
                    'code' => 404,
                    'success' => false,
                    'message' => 'No shipment found for this order_id.',
                    'data' => [],
                ], 404);
            }

            // Prefer awb_no if present
            $awb = $row->awb_no ?: null;

            // Try shipment_id from response_payload OR courier_reference
            if (!$shipmentId) {
                $shipmentId = (int) data_get($row->response_payload, 'created_response.shipment_id', 0);

                if (!$shipmentId && !empty($row->courier_reference)) {
                    if (preg_match('/shipment_id\s*=\s*(\d+)/i', (string)$row->courier_reference, $m)) {
                        $shipmentId = (int)$m[1];
                    }
                }
            }
        }

        try {
            // Prefer AWB tracking if we have AWB (more direct)
            if ($awb) {
                $res = $shiprocket->trackByAwb($awb);
            } elseif ($shipmentId) {
                $res = $shiprocket->trackByShipment($shipmentId);
            } else {
                return response()->json([
                    'code' => 422,
                    'success' => false,
                    'message' => 'Unable to resolve awb or shipment_id.',
                    'data' => [],
                ], 422);
            }

            // ✅ Return only “actual useful data”
            $shipmentTrack = data_get($res, 'tracking_data.shipment_track', []);
            $activities    = data_get($res, 'tracking_data.shipment_track_activities', []);

            // Sometimes response nesting differs; fallback if needed
            if (empty($shipmentTrack) && data_get($res, 'data.tracking_data.shipment_track')) {
                $shipmentTrack = data_get($res, 'data.tracking_data.shipment_track', []);
                $activities    = data_get($res, 'data.tracking_data.shipment_track_activities', []);
            }

            $data = [
                'input' => [
                    'awb' => $awb,
                    'shipment_id' => $shipmentId ?: null,
                ],
                'shipment_track' => $shipmentTrack,
                'activities'     => $activities,
            ];

            if ((int)$request->input('debug', 0) === 1) {
                $data['raw'] = $res; // only if you want full raw
            }

            return response()->json([
                'code' => 200,
                'success' => true,
                'message' => 'Tracking fetched successfully.',
                'data' => $data,
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'code' => 500,
                'success' => false,
                'message' => 'Failed to fetch tracking.',
                'data' => ['error' => $e->getMessage()],
            ], 500);
        }
    }

}