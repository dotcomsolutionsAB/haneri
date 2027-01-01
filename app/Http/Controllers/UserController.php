<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Models\AddressModel;
// use App\Models\OrderModel;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use App\Mail\UserRegisteredMail;
use App\Mail\WelcomeUserMail;
use App\Mail\PasswordResetMail;
use App\Models\CartModel;
use App\Models\OrderModel;
use App\Models\BrandModel;
use App\Models\CategoryModel;
use App\Models\ProductModel;
use App\Utils\MobileHelper;
use App\Utils\GuestCart;
use App\Models\OtpModel;
use App\Models\EmailLog;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
//use Illuminate\Support\Facades\Cookie;

class UserController extends Controller
{
    //
    // Register a new user – mobile normalised to rightmost 10 digits
    public function register(Request $request)
    {
        $request->merge(['mobile' => MobileHelper::normalize($request->input('mobile'))]);
        $validated = $request->validate([
            'name'          => 'required|string|max:255',
            'email'         => 'required|email',
            'password'      => 'required|string|min:8',
            'mobile'        => 'required|string|size:10|regex:/^[0-9]{10}$/',
            'gstin'         => [
                                'nullable',
                                'string',
                                'max:15',
                                'regex:/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/i',
                            ],
            'selected_type' => 'nullable|string',

        ]);

        $byEmail  = User::where('email', $validated['email'])->first();
        $byMobile = User::where('mobile', $validated['mobile'])->first();

        // Mobile match wins (including when email matches a different account)
        $isNewUser = false;

        if ($byMobile) {
            $user = $byMobile;
        } elseif ($byEmail) {
            $user = $byEmail;
        } else {
            $user      = $this->createUser($validated);
            $isNewUser = true;
        }

        // Welcome mail only for brand-new users
        if ($isNewUser && ! $request->boolean('suppress_welcome_mail')) {
            try {
                Log::info('Sending WelcomeUserMail to '.$user->email);
                Mail::to($user->email)->send(new WelcomeUserMail($user, 'Haneri'));
                EmailLog::record($user->email, WelcomeUserMail::class, 'sent', [
                    'recipient_user_id' => $user->id,
                    'subject'           => 'Welcome to Haneri 🎉',
                ]);
            } catch (\Throwable $e) {
                Log::error('Welcome email failed', ['error' => $e->getMessage()]);
                EmailLog::record($user->email, WelcomeUserMail::class, 'failed', [
                    'recipient_user_id' => $user->id,
                    'error_message'     => $e->getMessage(),
                ]);
            }
        }

        $token = $user->createToken('authToken')->plainTextToken;

        if ($isNewUser) {
            return response()->json([
                'message' => 'User registered successfully!',
                'data'    => $user->only(['name', 'email', 'mobile', 'role', 'gstin', 'selected_type']),
                'token'   => $token,
            ], 201);
        }

        return response()->json([
            'message' => 'User already exists. Signed in with new token.',
            'data'    => $user->only(['name', 'email', 'mobile', 'role', 'gstin', 'selected_type']),
            'token'   => $token,
        ], 200);
    }

    private function createUser(array $attrs): \App\Models\User
    {
        return User::create([
            'name'          => $attrs['name'],
            'email'         => $attrs['email'],
            'password'      => $attrs['password'], // plain; User model 'hashed' cast hashes once
            'mobile'        => $attrs['mobile'],
            'role'          => $attrs['role'] ?? 'customer',
            'selected_type' => $attrs['selected_type'] ?? null,
            'gstin'         => $attrs['gstin'] ?? null,
        ]);
    }

    public function guest_register(Request $request)
    {
        $cartId = $request->input('cart_id');
        if (!GuestCart::valid($cartId)) {
            return response()->json(['message' => 'Cart ID not found.'], 400);
        }

        $request->merge(['mobile' => MobileHelper::normalize($request->input('mobile'))]);
        $request->validate([
            'mobile' => 'required|string|size:10|regex:/^[0-9]{10}$/',
            'email'  => 'nullable|email',
        ]);
        $mobile = $request->input('mobile');

        // Issuing a login token is only allowed for a mobile that has just passed OTP
        // verification (request-otp / verify-otp). Without this anyone could take over
        // an existing account by posting its mobile number.
        $otpRow = OtpModel::where('mobile', $mobile)->where('status', 'valid')->first();
        if (! $otpRow || $otpRow->updated_at->lt(now()->subMinutes(30))) {
            return response()->json([
                'message' => 'Mobile number is not verified. Please verify the OTP and try again.',
            ], 403);
        }

        // Existing user: match by the verified mobile only. Matching by email would let
        // someone verify their own mobile and sign in as the owner of any email address.
        $existingUser = User::where('mobile', $mobile)->first();

        if ($existingUser) {
            $this->mergeGuestCart($cartId, (int) $existingUser->id);
            $token = $existingUser->createToken('authToken')->plainTextToken;
            $otpRow->update(['status' => 'invalid', 'otp' => null]);

            return response()->json([
                'message'      => 'Welcome back! Cart updated.',
                'token'        => $token,
                'user'         => $existingUser->only(['id', 'name', 'email', 'mobile', 'role']),
                'redirect_url' => config('app.redirect_after_register'),
            ], 200);
        }

        $validated = $request->validate([
            'name'   => 'required|string|max:255',
            'email'  => 'required|email|unique:users,email',
            'mobile' => 'required|string|size:10|regex:/^[0-9]{10}$/|unique:users,mobile',
        ]);

        $randomPassword = $this->generateRandomPassword(12);

        // All-or-nothing: user creation + cart migration
        [$user, $updated] = DB::transaction(function () use ($validated, $randomPassword, $cartId) {
            $user = $this->createUser([
                'name'     => $validated['name'],
                'email'    => $validated['email'],
                'password' => $randomPassword,
                'mobile'   => $validated['mobile'],
                'role'     => 'customer',
            ]);

            $updated = $this->mergeGuestCart($cartId, (int) $user->id);

            return [$user, $updated];
        });

        // Send credentials email to the user (don’t fail the whole flow if mail breaks)
        try {
            Mail::to($user->email)->send(new UserRegisteredMail($user, $randomPassword));
            EmailLog::record($user->email, UserRegisteredMail::class, 'sent', [
                'recipient_user_id' => $user->id,
                'subject'           => 'User Registered Mail',
            ]);
        } catch (\Throwable $e) {
            Log::error('UserRegisteredMail failed', ['error' => $e->getMessage()]);
            EmailLog::record($user->email, UserRegisteredMail::class, 'failed', [
                'recipient_user_id' => $user->id,
                'error_message'     => $e->getMessage(),
            ]);
        }

        // Log the user in
        $token = $user->createToken('authToken')->plainTextToken;
        $otpRow->update(['status' => 'invalid', 'otp' => null]);

        return response()->json([
            'message'      => 'User registered successfully! Cart updated and login credentials sent to email.',
            'password'     => $randomPassword,
            'token'        => $token,
            'user'         => $user->only(['id', 'name', 'email', 'mobile', 'role']),
            'redirect_url' => config('app.redirect_after_register'),
        ], 201);
    }

    // Get logged-in user details
    public function profile()
    {
        $user = Auth::user();

        return $user
            ? response()->json(['message' => 'Profile fetched successfully!', 'data' => $user->makeHidden(['id', 'otp', 'expires_at', 'created_at', 'updated_at'])], 200)
            : response()->json(['message' => 'User not found.'], 404);
    }

    // Update user details
    public function update(Request $request)
    {
        $user = Auth::user();

        if (!$user) {
            return response()->json(['message' => 'User not found.'], 404);
        }

        if ($request->filled('mobile')) {
            $request->merge(['mobile' => MobileHelper::normalize($request->input('mobile'))]);
        }
        $request->validate([
            'name' => 'sometimes|string|max:255',
            'email' => 'sometimes|email|unique:users,email,' . $user->id,
            'mobile' => 'sometimes|string|size:10|regex:/^[0-9]{10}$/|unique:users,mobile,' . $user->id,
            'password' => 'sometimes|string|min:8',
        ]);

        $updateData = [
            'name'   => $request->input('name', $user->name),
            'email'  => $request->input('email', $user->email),
            'mobile' => $request->filled('mobile') ? $request->input('mobile') : $user->mobile,
        ];
        if ($request->filled('password')) {
            $updateData['password'] = $request->input('password'); // plain; User model 'hashed' cast hashes once
        }
        $user->update($updateData);

        unset($user['id'], $user['created_at'], $user['updated_at']);

        return response()->json(['message' => 'User updated successfully!', 'data' => $user], 200);
    }

    /**
     * Fetch All Users with Search & Role Filter (Admin Only)
     */
    public function fetchUsers(Request $request)
    {
        try {
            // Ensure the user is an admin
            $admin = Auth::user();
            if ($admin->role !== 'admin') {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
            }

            // Read limit & offset (limit can be null)
            $limit = $request->input('limit');   // ❗ no default here
            $offset = $request->input('offset', 0);

            // Query Users
            $query = User::query();

            // Search by name, email, or mobile
            if ($request->filled('user_name')) {
                $needle = trim((string) $request->user_name);
                $query->where(function ($q) use ($needle) {
                    $q->where('name', 'like', '%' . $needle . '%')
                        ->orWhere('email', 'like', '%' . $needle . '%')
                        ->orWhere('mobile', 'like', '%' . $needle . '%');
                });
            }

            // Filter by role
            if ($request->filled('role')) {
                $query->where('role', $request->role);
            }

            // Count total (before pagination)
            $totalUsers = $query->count();

            // Apply pagination ONLY if limit is given
            if (!empty($limit)) {
                $query->offset($offset)->limit($limit);
            }

            $users = $query->get();

            return response()->json([
                'success' => true,
                'message' => 'Users fetched successfully!',
                'total_users' => $totalUsers,
                'data' => $users->makeHidden([
                    'email_verified_at',
                    'otp',
                    'expires_at',
                    'created_at',
                    'updated_at'
                ]),
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error fetching users: ' . $e->getMessage(),
            ], 500);
        }
    }
    // public function fetchUsers(Request $request)
    // {
    //     try {
    //         // Ensure the user is an admin
    //         $admin = Auth::user();
    //         if ($admin->role !== 'admin') {
    //             return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
    //         }

    //         // Set default limit and offset
    //         $limit = $request->input('limit', 10); // Default limit is 10
    //         $offset = $request->input('offset', 0); // Default offset is 0

    //         // Query Users
    //         $query = User::query();

    //         // Search by User Name
    //         if ($request->has('user_name')) {
    //             $query->where('name', 'like', '%' . $request->user_name . '%');
    //         }

    //         // Filter by Role
    //         if ($request->has('role')) {
    //             $query->where('role', $request->role);
    //         }

    //         // Get Filtered Users with Pagination
    //         $users = $query->offset($offset)->limit($limit)->get();

    //         // Get Total Users Count (for pagination)
    //         $totalUsers = $query->count();

    //         // Return Response
    //         return response()->json([
    //             'success' => true,
    //             'message' => 'Users fetched successfully!',
    //             'total_users' => $totalUsers,
    //             'data' => $users->makeHidden(['email_verified_at', 'otp', 'expires_at', 'created_at', 'updated_at']),
    //         ], 200);

    //     } catch (\Exception $e) {
    //         // Handle Errors
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Error fetching users: ' . $e->getMessage(),
    //         ], 500);
    //     }
    // }



    /**
     * Fetch total no of orders, brand, category and products
     */
    public function record_count()
    {
        try {
            $total_order    = OrderModel::count();
            $total_brand    = BrandModel::count();
            $total_category = CategoryModel::count();
            $total_product  = ProductModel::count();

            // Sales by order status
            $statusCounts = OrderModel::select('status', DB::raw('count(*) as count'))
            ->groupBy('status')
            ->pluck('count', 'status');

            // Total sales amount where status is completed
            $total_sales = OrderModel::where('status', 'completed')->sum('total_amount');

            // Last 5 orders with user name
            $last_5_orders = OrderModel::with('user:id,name')
                    ->select('user_id', 'total_amount', 'status')
                    ->latest()
                    ->limit(5)
                    ->get()
                    ->map(function ($order) {
                        return [
                            'user_name' => optional($order->user)->name,
                            'amount'    => $order->total_amount,
                            'status'    => $order->status,
                        ];
                    });

            // Monthly sales for current year
            $currentYear = Carbon::now()->year;

            $monthly_sales = OrderModel::selectRaw('MONTH(created_at) as month, SUM(total_amount) as total')
                    ->whereYear('created_at', $currentYear)
                    ->where('status', 'completed')
                    ->groupBy(DB::raw('MONTH(created_at)'))
                    ->pluck('total', 'month')
                    ->toArray();

            // Convert month numbers to names
            $monthNames = [];
            foreach (range(1, 12) as $m) {
            $monthName = Carbon::create()->month($m)->format('F');
            $monthNames[$monthName] = array_key_exists($m, $monthly_sales) ? round($monthly_sales[$m], 2) : 0.00;
            }
    
            return response()->json([
                'success' => true,
                'message' => 'Record counts fetched successfully!',
                'data' => [
                    'total_orders'   => $total_order,
                    'total_brands'   => $total_brand,
                    'total_categories' => $total_category,
                    'total_products' => $total_product,
                ],
                'order_status_counts' => [
                    'pending'     => $statusCounts['pending'] ?? 0,
                    'processing'  => $statusCounts['processing'] ?? 0,
                    'dispatched'  => $statusCounts['dispatched'] ?? 0,
                    'completed'   => $statusCounts['completed'] ?? 0,
                    'cancelled'   => $statusCounts['cancelled'] ?? 0,
                    'refunded'    => $statusCounts['refunded'] ?? 0,
                ],
                'total_sales'     => round($total_sales, 2),
                'recent_orders'   => $last_5_orders,
                'year_records'    => $monthNames,
            ], 200);
    
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error fetching record counts.',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function forgotPassword(Request $request)
    {
        $request->validate([
            'email' => 'required|email|exists:users,email'
        ]);

        $user = User::where('email', $request->email)->first();

        $newPassword = $this->generateRandomPassword();

        $user->password = bcrypt($newPassword);
        $user->save();

        try {
            Mail::to($user->email)->send(new PasswordResetMail($user, $newPassword));
            EmailLog::record($user->email, PasswordResetMail::class, 'sent', [
                'recipient_user_id' => $user->id,
                'subject'           => 'Your Reset Password',
            ]);
        } catch (\Exception $e) {
            EmailLog::record($user->email, PasswordResetMail::class, 'failed', [
                'recipient_user_id' => $user->id,
                'error_message'     => $e->getMessage(),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to send email. Try again later.',
                'error' => $e->getMessage()
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'A new password has been sent to your email address.',
            'data' => $newPassword
        ]);
    }

    private function generateRandomPassword($length = 12)
    {
        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!@#$%^&*()_-=+';
        return substr(str_shuffle(str_repeat($chars, $length)), 0, $length);
    }

    public function switchUser(Request $request)
    {
        // Validate the input data
        $validator = \Validator::make($request->all(), [
            'user_id' => 'required|integer|exists:users,id',  // Ensure the user_id exists in the users table
            'role' => 'required|string|in:customer,admin,manager,dealer,architect',  // Only valid roles
        ]);

        // Check if validation fails
        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()], 422);
        }

        // Get the validated data
        $userId = $request->input('user_id');
        $role = $request->input('role');

        try {
            // Find the user by user_id
            $user = User::findOrFail($userId);

            // Update the user's role
            $user->role = $role;
            //$user->selected_type = null;
            $user->save();  // Save the updated user

            // Return a success response
            return response()->json([
                'success' => true,
                'message' => 'User role updated successfully!',
                'data' => $user
            ], 200);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            // User not found
            return response()->json(['error' => 'User not found'], 404);
        } catch (\Exception $e) {
            // General error (e.g., database issues)
            return response()->json(['error' => 'Something went wrong: ' . $e->getMessage()], 500);
        }
    }

    // Admin-only hard delete (no soft deletes used)
    public function deleteUser(Request $request, $id)
    {
        $authUser = $request->user();

        if (($authUser->role ?? null) !== 'admin') {
            return response()->json([
                'code' => 403, 'success' => false,
                'message' => 'Only admins can delete users.',
                'data' => [],
            ], 403);
        }

        $user = User::find($id);
        if (!$user) {
            return response()->json([
                'code' => 404, 'success' => false,
                'message' => 'User not found.',
                'data' => [],
            ], 404);
        }

        try {
            // Revoke Sanctum tokens
            if (method_exists($user, 'tokens')) {
                $user->tokens()->delete();
            }

            // Hard delete permanently (no soft deletes)
            $user->forceDelete();

            return response()->json([
                'code' => 200, 'success' => true,
                'message' => 'User permanently deleted.',
                'data' => [],
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 500, 'success' => false,
                'message' => 'Failed to delete user.',
                'data' => ['error' => $e->getMessage()],
            ], 500);
        }
    }

    public function getProfile(Request $request, int $id)
    {
        // --- currency helpers -> return STRINGS, not floats ---
        $money = function ($v) {
            return number_format((float) $v, 2, '.', ''); // "6569.10"
        };
        $mulMoney = function ($a, $b) use ($money) {
            if (function_exists('bcmul')) {
                $prod = bcmul((string)$a, (string)((int)$b), 2); // "13138.20"
                // ensure standard formatting
                return number_format((float)$prod, 2, '.', '');
            }
            $raw = ((float)$a) * ((int)$b);
            return number_format(round($raw + 1e-8, 2), 2, '.', '');
        };

        $user = User::select('id','name','email','mobile','role','selected_type','gstin','created_at')
            ->with([
                'addresses' => function ($q) {
                    $q->select(
                        'id','user_id','name','contact_no',
                        'address_line1','address_line2','city','state',
                        'postal_code','country','is_default','gst_no'
                    );
                },
                'orders' => function ($q) {
                    $q->select(
                        'id','user_id','total_amount','status',
                        'payment_status','payment_mode','advance_amount','balance_amount',
                        'shipping_address','razorpay_order_id',
                        'created_at'
                    )
                    ->with([
                        'items' => function ($iq) {
                            $iq->select('id','order_id','product_id','variant_id','quantity','price')
                            ->with([
                                'product' => function ($pq) {
                                    $pq->select('id','name','slug');
                                },
                                'variant' => function ($vq) {
                                    $vq->select('id','product_id','variant_value','regular_price');
                                },
                            ]);
                        },
                        'payments' => function ($pq) {
                            $pq->select('id','order_id','amount','status','created_at');
                        },
                    ])
                    ->orderByDesc('id');
                },
            ])
            ->find($id);

        if (!$user) {
            return response()->json([
                'code'    => 404,
                'success' => false,
                'message' => 'User not found.',
                'data'    => [],
            ], 404);
        }

        $payload = [
            'user'      => [
                'id'            => $user->id,
                'name'          => $user->name,
                'email'         => $user->email,
                'mobile'        => $user->mobile,
                'role'          => $user->role,
                'selected_type' => $user->selected_type,
                'gstin'         => $user->gstin,
                'joined_at'     => optional($user->created_at)->toIso8601String(),
            ],
            'addresses' => $user->addresses->map(function ($a) {
                return [
                    'id'            => $a->id,
                    'user_id'       => $a->user_id,
                    'name'          => $a->name,
                    'contact_no'    => $a->contact_no,
                    'address_line1' => $a->address_line1,
                    'address_line2' => $a->address_line2,
                    'city'          => $a->city,
                    'state'         => $a->state,
                    'postal_code'   => $a->postal_code,
                    'country'       => $a->country,
                    'is_default'    => (int) $a->is_default,
                    'gst_no'        => $a->gst_no,
                ];
            })->values(),
            'orders'    => $user->orders->map(function ($o) use ($money, $mulMoney) {
                return [
                    'id'                => $o->id,
                    'total_amount'      => $money($o->total_amount),      // STRING "32845.50"
                    'status'            => $o->status,
                    'payment_status'    => $o->payment_status,
                    'payment_mode'      => $o->payment_mode,
                    'advance_amount'    => $o->advance_amount,
                    'balance_amount'    => $o->balance_amount,
                    'shipping_address'  => $o->shipping_address,
                    'razorpay_order_id' => $o->razorpay_order_id,
                    'created_at'        => optional($o->created_at)->toIso8601String(),
                    'items'             => $o->items->map(function ($it) use ($money, $mulMoney) {
                        return [
                            'id'         => $it->id,
                            'product_id' => $it->product_id,
                            'variant_id' => $it->variant_id,
                            'quantity'   => (int) $it->quantity,
                            'price'      => $money($it->price),                       // STRING "6569.10"
                            'subtotal'   => $mulMoney($it->price, $it->quantity),     // STRING "13138.20"
                            'product'    => $it->product ? [
                                'id'   => $it->product->id,
                                'name' => $it->product->name,
                                'slug' => $it->product->slug,
                            ] : null,
                            'variant'    => $it->variant ? [
                                'id'            => $it->variant->id,
                                'variant_value' => $it->variant->variant_value,
                                'regular_price' => $money($it->variant->regular_price), // STRING
                            ] : null,
                        ];
                    })->values(),
                    'payments'          => $o->payments->map(function ($p) use ($money) {
                        return [
                            'id'         => $p->id,
                            'amount'     => $money($p->amount), // STRING
                            'status'     => $p->status,
                            'created_at' => optional($p->created_at)->toIso8601String(),
                        ];
                    })->values(),
                ];
            })->values(),
        ];

        return response()->json([
            'code'    => 200,
            'success' => true,
            'message' => 'Profile fetched successfully!',
            'data'    => $payload,
        ], 200);
    }

    /**
     * Move guest cart rows onto a logged-in user, merging quantities whenever the
     * user already has the same product + variant in their cart.
     */
    private function mergeGuestCart(string $cartId, int $userId): int
    {
        if (trim($cartId) === '') {
            return 0;
        }

        $guestItems = CartModel::where('user_id', $cartId)->get();
        $merged = 0;

        foreach ($guestItems as $guestItem) {
            $existing = CartModel::where('user_id', (string) $userId)
                ->where('product_id', $guestItem->product_id)
                ->where(function ($query) use ($guestItem) {
                    if ($guestItem->variant_id === null) {
                        $query->whereNull('variant_id');
                    } else {
                        $query->where('variant_id', $guestItem->variant_id);
                    }
                })
                ->first();

            if ($existing) {
                $existing->quantity = (int) $existing->quantity + (int) $guestItem->quantity;
                if (! $existing->source && $guestItem->source) {
                    $existing->source = $guestItem->source;
                    $existing->attribution = $guestItem->attribution;
                }
                $existing->save();
                $guestItem->delete();
            } else {
                $guestItem->user_id = (string) $userId;
                $guestItem->save();
            }

            $merged++;
        }

        return $merged;
    }

    /**
     * Issue a short-lived Sanctum token so an admin can browse the storefront as this user.
     */
    public function impersonate(Request $request, $id)
    {
        $admin = $request->user();
        if (($admin->role ?? null) !== 'admin') {
            return response()->json([
                'code' => 403,
                'success' => false,
                'message' => 'Only admins can impersonate users.',
                'data' => [],
            ], 403);
        }

        $user = User::find($id);
        if (!$user) {
            return response()->json([
                'code' => 404,
                'success' => false,
                'message' => 'User not found.',
                'data' => [],
            ], 404);
        }

        if ((int) $user->id === (int) $admin->id) {
            return response()->json([
                'code' => 422,
                'success' => false,
                'message' => 'You cannot impersonate your own account.',
                'data' => [],
            ], 422);
        }

        if (($user->role ?? '') === 'admin') {
            return response()->json([
                'code' => 422,
                'success' => false,
                'message' => 'Admin accounts cannot be impersonated.',
                'data' => [],
            ], 422);
        }

        $tokenName = 'impersonation:'.$admin->id;
        $user->tokens()->where('name', $tokenName)->delete();
        $token = $user->createToken($tokenName)->plainTextToken;

        Log::info('Admin impersonated user', [
            'admin_id' => $admin->id,
            'user_id' => $user->id,
            'user_role' => $user->role,
        ]);

        return response()->json([
            'code' => 200,
            'success' => true,
            'message' => 'Impersonation started.',
            'data' => [
                'token' => $token,
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'mobile' => $user->mobile,
                    'role' => $user->role,
                    'selected_type' => $user->selected_type,
                    'gstin' => $user->gstin,
                ],
            ],
        ]);
    }

}
