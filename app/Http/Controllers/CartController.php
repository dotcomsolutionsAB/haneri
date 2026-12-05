<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\CartModel;
use App\Models\QuotationModel;
use App\Models\OrderItemModel; // not needed here, ignore
use App\Models\User; // if needed
use App\Models\UsersDiscountModel;
use App\Models\UploadModel;
use App\Models\ProductModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Illuminate\Support\Facades\Cookie;
use App\Utils\GuestCart;
use App\services\AbandonedCartService;
use Str;
use Hash;

class CartController extends Controller
{
    //
    // Store
    public function store(Request $request)
    {
        $request->validate([
            'product_id' => 'required|integer|exists:t_products,id',
            'variant_id' => 'nullable|integer|exists:t_product_variants,id',
            'quantity' => 'required|integer|min:1',
            'cart_id' => 'nullable|string'
        ]);

        $product = ProductModel::find($request->input('product_id'));
        if (!$product || !$product->is_ecommerce) {
            return response()->json([
                'message' => 'This product is not available for purchase. Please send an enquiry instead.',
                'data' => [],
            ], 422);
        }

        if ($request->filled('variant_id')) {
            $variant = \App\Models\ProductVariantModel::where('id', $request->input('variant_id'))
                ->where('product_id', $product->id)
                ->first();
            if (! $variant || ! ($variant->is_ecommerce ?? true)) {
                return response()->json([
                    'message' => 'This option is not available for purchase. Please send an enquiry instead.',
                    'data' => [],
                ], 422);
            }
        }

        $user = Auth::guard('sanctum')->user();

        if ($user) {
            if ($user->role === 'admin') {
                return response()->json([
                    'success' => false,
                    'message' => 'Admin accounts cannot add products to the cart.',
                ], 403);
            }
            $userId = $user->id;
        } else {
            $cartId = $request->input('cart_id');
            if (!GuestCart::valid($cartId)) {
                do {
                    $cartId = (string) Str::uuid();
                } while (CartModel::where('user_id', $cartId)->exists());
            }
            $userId = $cartId;
        }

        // FIND if item already in cart
        $existingCartItem = CartModel::where('user_id', $userId)
            ->where('product_id', $request->input('product_id'))
            ->where(function ($q) use ($request) {
                if ($request->filled('variant_id')) {
                    $q->where('variant_id', $request->input('variant_id'));
                } else {
                    $q->whereNull('variant_id');
                }
            })
            ->first();

        $attr = \App\Support\TrafficAttribution::fromRequest($request);

        if ($existingCartItem) {
            // Update the quantity
            $existingCartItem->quantity += $request->input('quantity');
            if (empty($existingCartItem->source) && $attr['source']) {
                $existingCartItem->source = $attr['source'];
                $existingCartItem->attribution = $attr['attribution'];
            }
            $existingCartItem->save();
            $cart = $existingCartItem;
        } else {
            // Create new cart row
            $cart = CartModel::create([
                'user_id' => $userId,
                'product_id' => $request->input('product_id'),
                'variant_id' => $request->input('variant_id', null),
                'quantity' => $request->input('quantity'),
                'source' => $attr['source'],
                'attribution' => $attr['attribution'],
            ]);
        }

        unset($cart['id'], $cart['created_at'], $cart['updated_at']);

        return response()->json(['message' => 'Item added to cart successfully!', 'data' => $cart], 201);
    }

    public function createCartFromQuotation(Request $request)
    {
        $request->validate([
            'quotation_id' => ['required', 'integer', 'exists:t_quotations,id'],
            // optional: if you want to replace cart instead of merge
            'mode' => ['nullable', 'in:merge,replace'],
        ]);

        $user = Auth::guard('sanctum')->user();
        if (!$user) {
            return response()->json([
                'message' => 'Unauthorized.',
                'data' => []
            ], 401);
        }

        // ✅ Only architect / dealer
        if (!in_array($user->role, ['architect', 'dealer'], true)) {
            return response()->json([
                'message' => 'Only architect/dealer can create cart from quotation.',
                'data' => []
            ], 403);
        }

        $quotationId = (int) $request->input('quotation_id');
        $mode = $request->input('mode', 'merge'); // merge by default

        // Load quotation with items
        $quotation = QuotationModel::with('items')
            ->where('id', $quotationId)
            ->first();

        if (!$quotation) {
            return response()->json([
                'message' => 'Quotation not found.',
                'data' => []
            ], 404);
        }

        // ✅ Security: ensure this quotation belongs to logged-in user
        // (If admins should be allowed, add role check and bypass accordingly)
        if ((int)$quotation->user_id !== (int)$user->id) {
            return response()->json([
                'message' => 'You are not allowed to use this quotation.',
                'data' => []
            ], 403);
        }

        if ($quotation->items->isEmpty()) {
            return response()->json([
                'message' => 'Quotation has no items.',
                'data' => []
            ], 422);
        }

        DB::beginTransaction();
        try {
            $userId = $quotation->user_id; // cart owner (same as quotation user)

            // optional: replace cart
            if ($mode === 'replace') {
                CartModel::where('user_id', (string)$userId)->delete();
            }

            foreach ($quotation->items as $qi) {
                $productId = (int) $qi->product_id;
                $variantId = $qi->variant_id ? (int)$qi->variant_id : null;
                $qty       = max(1, (int)$qi->quantity);

                $product = ProductModel::find($productId);
                if (!$product || !$product->is_ecommerce) {
                    continue;
                }
                if ($variantId) {
                    $variant = \App\Models\ProductVariantModel::find($variantId);
                    if (! $variant || ! ($variant->is_ecommerce ?? true)) {
                        continue;
                    }
                }

                // Find existing cart row for same product + same variant/null variant
                $existing = CartModel::where('user_id', (string)$userId)
                    ->where('product_id', $productId)
                    ->where(function ($q) use ($variantId) {
                        if ($variantId) {
                            $q->where('variant_id', $variantId);
                        } else {
                            $q->whereNull('variant_id');
                        }
                    })
                    ->lockForUpdate()
                    ->first();

                $attr = \App\Support\TrafficAttribution::fromRequest($request);
                if ($existing) {
                    $existing->quantity += $qty;
                    if (empty($existing->source) && $attr['source']) {
                        $existing->source = $attr['source'];
                        $existing->attribution = $attr['attribution'];
                    }
                    $existing->save();
                } else {
                    CartModel::create([
                        'user_id'    => (string)$userId,     // important: your cart uses string
                        'product_id' => $productId,
                        'variant_id' => $variantId,
                        'quantity'   => $qty,
                        'source'     => $attr['source'],
                        'attribution'=> $attr['attribution'],
                    ]);
                }
            }

            DB::commit();

            // Return updated cart (you can also include product/variant if you want)
            $cart = CartModel::where('user_id', (string)$userId)->get();

            if ($cart->isEmpty()) {
                return response()->json([
                    'message' => 'No purchasable products found in this quotation.',
                    'data' => [
                        'quotation_id' => $quotation->id,
                        'user_id'      => $userId,
                        'mode'         => $mode,
                        'cart'         => $cart,
                    ]
                ], 422);
            }

            return response()->json([
                'message' => 'Cart created from quotation successfully!',
                'data' => [
                    'quotation_id' => $quotation->id,
                    'user_id'      => $userId,
                    'mode'         => $mode,
                    'cart'         => $cart,
                ]
            ], 200);

        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error('createCartFromQuotation failed: '.$e->getMessage());

            return response()->json([
                'message' => 'Failed to create cart from quotation.',
                'data' => [
                    'error' => $e->getMessage(),
                ]
            ], 500);
        }
    }

    // View All Cart Items for a User
    public function index(Request $request)
    {
        // Manually check for Bearer Token (optional)
        $token = $request->bearerToken();
        $user = null; // Initialize the $user variable to avoid "undefined variable" error

        if ($token) {
            $user = Auth::guard('sanctum')->user(); // Manually authenticate using Sanctum
        }

        if ($user) {

            if ($user->role == 'admin') {
                $request->validate([
                    'user_id' => 'required|integer|exists:users,id',
                ]);
                $user_id =  $request->input('user_id');
            } else {
                $user_id =  $user->id;
            }

            $userId = $user->id;
        } else {
            // Retrieve the cart_id from cookies
            //$cartId = $request->cookie('cart_id');

            // Replace with Normal Request Input
            $cartId = $request->input('cart_id');

            // Check if the cart_id exists in the cookies
            if (!GuestCart::valid($cartId)) {
                return response()->json(['message' => 'Cart not found.'], 404);
            }

            $user_id = $cartId;
        }

        // Fetch cart items associated with this cart_id (for guest users)
        $cartItems = CartModel::where('user_id', $user_id)->get();

        // ✅ Fetch with relations first (so we can calculate total weight)
        $cartItemsRaw = CartModel::with(['user', 'product', 'variant']) // Assuming relationships are defined
            ->where('user_id', $user_id)
            ->get();

        // ✅ Total weight from product_variants.weight * quantity
        $totalWeight = round($cartItemsRaw->sum(function ($item) {
            $weight = (float) ($item->variant?->weight ?? 0);
            $qty    = (int) ($item->quantity ?? 0);
            return $weight * $qty;
        }),2);

        $cartItems = $cartItemsRaw
            ->map(function ($cartItem) use ($user) {
                // Make sure to hide the unwanted fields from the product and variant
                if ($cartItem->user) {
                    $cartItem->user->makeHidden(['created_at', 'updated_at']);
                }

                if ($cartItem->product) {
                    $cartItem->product->makeHidden(['created_at', 'updated_at']);
                }

                if ($cartItem->variant) {
                    $cartItem->variant->makeHidden(['created_at', 'updated_at']);
                }

                // Get variant_value from ProductVariantModel
                $variantType = $cartItem->variant->optionLabel();

                $variant_id = $cartItem->variant->id;

                $discount = 0; // default: no discount

                if ($user && $cartItem->variant) {
                    $variantId = $cartItem->variant->id;

                    // Try user-specific discount first
                    $discount = UsersDiscountModel::where('user_id', $user->id)
                        ->where('product_variant_id', $variantId)
                        ->value('discount');

                    // Fallback to role-based discount
                    if ($discount === null) {
                        switch ($user->role) {
                            case 'customer':
                                $discount = $cartItem->variant->customer_discount;
                                break;
                            case 'dealer':
                                $discount = $cartItem->variant->dealer_discount;
                                break;
                            case 'architect':
                                $discount = $cartItem->variant->architect_discount;
                                break;
                            default:
                                $discount = 0;
                                break;
                        }
                    }
                } else {
                    // guest user — apply customer discount for display (same as customer role)
                    $discount = $cartItem->variant ? ($cartItem->variant->customer_discount ?? 0) : 0;
                }

                $cartItem->selling_price = $this->price($cartItem->variant->regular_price, $discount);

                // Get the file URLs from the UploadModel for photo_ids
                $photoIds = explode(',', $cartItem->variant->photo_id); // Split comma-separated IDs

                // Get file paths from UploadModel and prepend the domain URL
                $fileUrls = UploadModel::whereIn('id', $photoIds)
                    ->pluck('file_path') // Assuming the field storing the file path is 'file_path'
                    ->map(function ($filePath) {
                        return url('storage/' . $filePath); // Prepend 'storage/' or adjust it based on your file storage setup
                    })
                    ->toArray();

                // Optionally hide fields on the cart item itself
                $cartItem->makeHidden(['created_at', 'updated_at']);

                return [
                    'id' => $cartItem->id,
                    'user_name' => $cartItem->user?->name ?? $cartItem->user_id,
                    'product_id' => $cartItem->product->id,
                    'product_name' => $cartItem->product->name,
                    'variant_id' => $variant_id,
                    'variant_value' => $variantType,
                    'selling_price' => $cartItem->selling_price,
                    'discount' => (float) $discount,
                    'quantity' => $cartItem->quantity,
                    'file_urls' => $fileUrls,
                ];
            });

        return $cartItems->isNotEmpty()
            ? response()->json([
                'message'      => 'Cart items fetched successfully!',
                'data'         => $cartItems,
                'count'        => count($cartItems),
                'total_weight' => $totalWeight,
            ], 200)
            : response()->json([
                'message'      => 'Your cart is empty.',
                'data'         => [],
                'count'        => 0,
                'total_weight' => 0,
            ], 400);
    }
    // Inside the CartController class
    private function price($regularPrice, $discount)
    {
        $discountedPrice = number_format($regularPrice - ($regularPrice * ($discount / 100)), 2);
        return $discountedPrice;
    }

    // Update Cart Item
    public function update(Request $request, $id)
    {
        // $user = Auth::user(); 
        // Check for Bearer Token (Authenticated User)
        $user = Auth::guard('sanctum')->user(); 
        $user_id = null;

        // if ($user->role == 'admin') {
        //     $request->validate([
        //         'user_id' => 'required|integer|exists:users,id',
        //     ]);  
        //     $user_id =  $request->input('user_id');
        // }

        // else {
        //     $user_id =  $user->id;
        // }

        if ($user) {
            // If admin, require 'user_id' in request
            if ($user->role == 'admin') {
                $request->validate([
                    'user_id' => 'required|integer|exists:users,id',
                ]);  
                $user_id = $request->input('user_id');
            } else {
                $user_id = $user->id;
            }
        } else {
            // If no Bearer Token, check for 'cart_id' cookie
            // $cartId = $request->cookie('cart_id');

            // initialize
            $cartId = null;
            // For guest users, get cart_id from request input
            $cartId = $request->input('cart_id');
    
            if (!GuestCart::valid($cartId)) {
                return response()->json(['message' => 'Your cart is empty.'], 400);
            }
    
            $user_id = $cartId; // Use cart_id as user_id for guest users
        }

        $cartItem = CartModel::where('user_id', $user_id)->find($id);
        if (!$cartItem) {
            return response()->json(['message' => 'Cart item not found.'], 404);
        }

        $request->validate([
            'quantity' => 'required|integer|min:1',
        ]);

        $cartItem->update([
            'quantity' => $request->input('quantity', $cartItem->quantity),
        ]);

        unset($cartItem['id'], $cartItem['created_at'], $cartItem['updated_at']);

        return response()->json(['message' => 'Cart item updated successfully!', 'data' => $cartItem], 200);
    }

    // Delete Cart Item
    public function destroy(Request $request, $id)
    {
        // Check for Bearer Token (Authenticated User)
        $user = Auth::guard('sanctum')->user(); 
        $user_id = null;

        if ($user) {
            // If admin, require 'user_id' in request
            if ($user->role == 'admin') {
                $request->validate([
                    'user_id' => 'required|integer|exists:users,id',
                ]);  
                $user_id = $request->input('user_id');
            } else {
                $user_id = $user->id;
            }
        } else {
            // initialize
            $cartId = null;
            // For guest users, get cart_id from request input
            $cartId = $request->input('cart_id');
    
            if (!GuestCart::valid($cartId)) {
                return response()->json(['message' => 'Your cart is empty.'], 400);
            }
    
            $user_id = $cartId; // Use cart_id as user_id for guest users
        }


        $cartItem = CartModel::where('user_id', $user_id)->find($id);

        if (!$cartItem) {
            return response()->json(['message' => 'Cart item not found.'], 404);
        }

        $cartItem->delete();

        return response()->json(['message' => 'Cart item deleted successfully!'], 200);
    }

    public function restore(Request $request, AbandonedCartService $carts)
    {
        $data = $request->validate([
            'token' => 'required|string|max:80',
        ]);

        $user = Auth::guard('sanctum')->user();
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Sign in to restore your cart.',
            ], 401);
        }

        $result = $carts->restore($user, $data['token']);

        return response()->json($result['body'], $result['status']);
    }
}
