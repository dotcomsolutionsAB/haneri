<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Cookie;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\QuotationController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\CouponController;
use App\Http\Controllers\AddressController;
use App\Http\Controllers\RazorpayController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\UsersDiscountController;
use App\Http\Controllers\DelhiveryServiceController;
use App\Http\Controllers\ShiprocketController;
use App\Http\Controllers\UploadController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\SmsAlertTestController;
use App\Http\Controllers\ContactFormController;
use App\Http\Controllers\NotificationTemplateController;
use App\Http\Controllers\WhatsAppLogController;
use App\Http\Controllers\ReturnRequestController;
use App\Http\Controllers\SeoController;

use App\Http\Controllers\BlogController;
use App\Http\Controllers\SiteConfigController;
use App\Http\Controllers\AbandonedCartController;
use App\Http\Controllers\CronController;
use App\Http\Controllers\ShipmentWebhookController;
use App\Http\Controllers\TrackingRedirectController;

Route::post('/register', [AuthController::class, 'register']); // Register (normal or Google)
Route::post('/login/{otp?}', [AuthController::class, 'login']); // Login (normal, OTP, or Google)
Route::post('/generate-otp', [AuthController::class, 'generate_otp']); // Generate OTP for mobile login

Route::post('/make_user', [UserController::class, 'guest_register']);
Route::post('/forgot_password', [UserController::class, 'forgotPassword']);

Route::post('/request-otp', [AuthController::class, 'request_otp'])->middleware('throttle:otp-request');
Route::post('/verify-otp', [AuthController::class, 'verify_otp'])->middleware('throttle:otp-verify');
Route::post('/test/sms-alert', [SmsAlertTestController::class, 'sendTestOtp']);
Route::post('/delivery/shipping-cost', [DelhiveryServiceController::class, 'getShippingCost']);
Route::post('/delivery/track', [DelhiveryServiceController::class, 'trackShipments']);
Route::post('/shiprocket/rates', [ShiprocketController::class, 'getShippingRates']);
Route::match(['get', 'post'], '/cron/cancel-stale-orders', [CronController::class, 'cancelStaleOrders']);
Route::post('/orders/access', [OrderController::class, 'access'])->middleware('throttle:20,1');
Route::get('/track/{awb}', [TrackingRedirectController::class, 'show'])->middleware('throttle:60,1');

// Route::middleware(['cors'])->group(function () {
    Route::prefix('cart')->group(function () {
        Route::post('/fetch', [CartController::class, 'index']);             // Get all cart items for a user
        Route::post('/add', [CartController::class, 'store']);         // Add an item to the cart
        Route::post('/update/{id}', [CartController::class, 'update']); // Update an item in the cart
        Route::delete('/remove/{id}', [CartController::class, 'destroy']);// Remove an item from the cart
        Route::post('/cart-from-quotation', [CartController::class, 'createCartFromQuotation']);
        Route::post('/restore', [CartController::class, 'restore']);

    });
// });

Route::prefix('products')->group(function () {
    Route::post('/get_products/{id?}', [ProductController::class, 'index']);          // List all products
    Route::post('/get_models', [ProductController::class, 'getProductModels']); 
    Route::get('/product_slug/{slug}', [ProductController::class, 'show']);     // Get details of a single product
    Route::get('/unique_variant', [ProductController::class, 'unique_type']);     // Get details of a single product
});

// Category Routes
Route::prefix('categories')->group(function () {
    Route::post('/fetch', [CategoryController::class, 'index']);         // List all categories
    Route::post('/fetch/{id}', [CategoryController::class, 'show']);      // Get details of a single category
});

// Brand Routes
Route::prefix('brands')->group(function () {
    Route::post('/fetch', [BrandController::class, 'index']);            // List all brands
    Route::post('/fetch/{id}', [BrandController::class, 'show']);         // Get details of a single brand
});

Route::get('/site/config', [SiteConfigController::class, 'index']);
Route::post('/contact/create', [ContactFormController::class, 'create']);
Route::get('/blogs', [BlogController::class, 'index']);
Route::get('/blogs/{slug}', [BlogController::class, 'showBySlug']);
Route::get('/seo/pages/{pageKey}', [SeoController::class, 'show']);

Route::middleware(['auth:sanctum'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);     // Log out the user
    Route::get('/profile', [UserController::class, 'profile']);    // Get logged-in user details
    
    // User Routes
    Route::prefix('users')->group(function () {
        Route::post('/register', [UserController::class, 'register']); // Register a new user
        Route::post('/update', [UserController::class, 'update']);     // Update user details
    });
    
    // for architect and dealer
    Route::middleware('role:architect,dealer')->group(function () {    
        // Quotation Routes
        Route::prefix('quotation')->group(function () {
            Route::get('/fetch', [QuotationController::class, 'index']);            // List all orders for a user
            Route::get('/{id}', [QuotationController::class, 'show']);         // Get details of a single order
            Route::post('/', [QuotationController::class, 'store']);           // Create a new order
            Route::delete('/{id}', [QuotationController::class, 'delete']);           // Create a new quotation
        });
    });

    Route::middleware('role:admin')->group(function () {
        Route::get('/seo/pages', [SeoController::class, 'index']);
        Route::put('/seo/pages/{pageKey}', [SeoController::class, 'update']);

        Route::prefix('blogs')->group(function () {
            Route::post('/fetch/{id?}', [BlogController::class, 'adminIndex']);
            Route::post('/create', [BlogController::class, 'store']);
            Route::post('/upload-image', [BlogController::class, 'uploadContentImage']);
            Route::post('/update/{id}', [BlogController::class, 'update']);
            Route::delete('/delete/{id}', [BlogController::class, 'destroy']);
        });
        
        // Product Routes
        Route::prefix('products')->group(function () {
            Route::get('/variant-dimensions', [ProductController::class, 'variantDimensions']);
            Route::put('/variant-dimensions', [ProductController::class, 'updateVariantDimensions']);
            Route::post('/register', [ProductController::class, 'store']);         // Add a new product (Admin only)
            Route::post('/upload-description-image', [ProductController::class, 'uploadDescriptionImage']);
            Route::post('/{productId}/variants', [ProductController::class, 'addVariant']); // create variant(s)
            Route::post('/{variant_id}/banners', [ProductController::class, 'uploadBanner']); // upload banner by variant id
            Route::post('/{variant}/photos', [ProductController::class, 'uploadPhotos']); // upload banner by variant id
            Route::post('/{variant}/glb-model', [ProductController::class, 'upload3dFile']);
            Route::post('/{variant}/model-placeholder', [ProductController::class, 'upload3dPlaceholder']);
            Route::delete('/variants/{variant}/glb-model', [UploadController::class, 'deleteVariant3dFile']);
            Route::delete('/variants/{variant}/model-placeholder', [UploadController::class, 'deleteVariant3dPlaceholder']);
            Route::delete('/variants/{variantId}', [ProductController::class, 'deleteVariant']); // Delete variant by id
            Route::delete('/variants/{variant}/photos/{upload}',  [UploadController::class, 'deleteVariantPhoto']);
            Route::delete('/variants/{variant}/banners/{upload}', [UploadController::class, 'deleteVariantBanner']);
            Route::patch('/uploads/{upload}', [UploadController::class, 'updateAltText']);
            Route::put('/{id}', [ProductController::class, 'update']);     // Update a product (Admin only)
            Route::delete('/{id}', [ProductController::class, 'destroy']); // Delete a product (Admin only)
            Route::post('/import', [ProductController::class, 'importProductsFromCsv']);
            Route::get('/pull_images', [ProductController::class, 'mapVariantImagesToPhotoId']);
            Route::post('/get_admin/{id?}', [ProductController::class, 'index_admin']);            
            Route::post('/{productId}/features', [ProductController::class, 'addFeature']);
            Route::delete('/features/{id}', [ProductController::class, 'deleteFeature']);
        });
        Route::get('/get_profile/{id?}', [UserController::class, 'getProfile']);
        // for all orders
        Route::post('/fetch_all', [OrderController::class, 'fetchOrders']); // List all orders for admin
        Route::post('/orders/export-excel', [OrderController::class, 'exportExcel']);
        Route::get('/fetch_order_detail/{id}', [OrderController::class, 'fetchOrderDetails']); //Fetch order detail for admin
        Route::post('/orders/admin-create', [OrderController::class, 'adminStore']); // Prepaid order without Razorpay
        Route::post('/status/{id}/update', [InvoiceController::class, 'updateOrderStatus']); // updated order status
        Route::post('/orders/{id}/regenerate-invoice', [InvoiceController::class, 'regenerateOrderInvoice']);
        Route::post('/orders/{id}/balance-received', [InvoiceController::class, 'markBalanceReceived']); // Part COD balance
        Route::get('/orders/{id}/preview-invoice', [InvoiceController::class, 'previewOrderInvoice']);

        // for all users 
        Route::post('/all_users', [UserController::class, 'fetchUsers']); // List all users for admin
        Route::delete('/delete/{id}', [UserController::class, 'deleteUser']);
        Route::post('/users/{id}/impersonate', [UserController::class, 'impersonate']);

        Route::prefix('users')->group(function () {
            Route::get('/admin_dashboard', [UserController::class, 'record_count']); //get product count
        });

        // Users Discount Routes
        Route::prefix('discount')->group(function () {
            Route::post('/add', [UsersDiscountController::class, 'store']); // Add a new discount record 
            Route::post('/fetch/{id?}', [UsersDiscountController::class, 'fetch']); // Fetch record
            Route::post('/edit/{id}', [UsersDiscountController::class, 'update']); // Update record
            Route::delete('/{id}', [UsersDiscountController::class, 'delete']); // Delete record
        });

        // delhivery
        Route::prefix('delivery')->group(function () {
            Route::get('/deliveryone/test', [DelhiveryServiceController::class, 'test']);
            Route::post('/make_order', [DelhiveryServiceController::class, 'createOrder']); // Raw data passing
            // manual creation through checking shipment detail before create(admin)
            Route::get('/warehouses', [DelhiveryServiceController::class, 'listWarehouses']);
            Route::post('/check_shipment', [DelhiveryServiceController::class, 'checkShipment']); // check shipment all datas
            Route::post('/punch_shipment', [DelhiveryServiceController::class, 'punchShipment']); // after check punch
            Route::post('/cancel_shipment', [DelhiveryServiceController::class, 'cancelShipment']); // cancel ready-to-ship packages
            Route::post('/create_ship_by_order', [DelhiveryServiceController::class, 'createShipByOrder']); // create shipment and save in db

            // All checks
            Route::post('/fetch_shipments/{id?}', [DelhiveryServiceController::class, 'fetchShipment']); // fetch from db
            // Route::post('/delivery/track', [DelhiveryServiceController::class, 'trackShipments']);
            Route::get('/pincode-serviceability', [DelhiveryServiceController::class, 'checkPincodeServiceability']);
            // Route::post('/delivery/shipping-cost', [DelhiveryServiceController::class, 'getShippingCost']);
            Route::post('/expected-time', [DelhiveryServiceController::class, 'getTat']);

            // optional separate setup api
            // Route::post('/auto_ship_setup/{orderId}', [DelhiveryServiceController::class, 'autoShipSetup']);

        });
        // Ship Rocket
        Route::prefix('shiprocket')->group(function () {
            Route::post('/create-shipment', [ShiprocketController::class, 'createShipment']);
            Route::post('/book', [ShiprocketController::class, 'book']);
            Route::post('/punch-order/{order_id}', [ShiprocketController::class, 'punchOrderById']); // Puunch by order
            Route::post('/punch-by-payload', [ShiprocketController::class, 'punchByPayload']); // Punch by payload
            Route::post('/cancel', [ShiprocketController::class, 'cancelOrder']);  // Cancel order
            // Route::post('/rates', [ShiprocketController::class, 'getShippingRates']); // get shipping cost
            Route::post('/tat', [ShiprocketController::class, 'getTat']); // get Tat            
            Route::post('/track', [ShiprocketController::class, 'trackShipment']);  // track 
        });


        Route::post('/switch_user', [UserController::class, 'switchUser']);

        // Category mutations (admin only)
        Route::prefix('categories')->group(function () {
            Route::post('/', [CategoryController::class, 'store']);
            Route::put('/{id}', [CategoryController::class, 'update']);
            Route::delete('/{id}', [CategoryController::class, 'destroy']);
        });

        // Brand mutations (admin only)
        Route::prefix('brands')->group(function () {
            Route::post('/', [BrandController::class, 'store']);
            Route::put('/{id}', [BrandController::class, 'update']);
            Route::delete('/{id}', [BrandController::class, 'destroy']);
        });

        // Coupon admin mutations
        Route::prefix('coupons')->group(function () {
            Route::post('/fetch', [CouponController::class, 'fetchAll']);
            Route::post('/create', [CouponController::class, 'create']);
            Route::post('/update/{id}', [CouponController::class, 'update']);
            Route::delete('/delete/{id}', [CouponController::class, 'delete']);
        });

        Route::post('/contact/fetch', [ContactFormController::class, 'fetch']);
        Route::post('/whatsapp-logs/fetch', [WhatsAppLogController::class, 'fetch']);
        Route::post('/shipment-webhook-logs/fetch', [ShipmentWebhookController::class, 'fetch']);
        Route::get('/notifications/templates', [NotificationTemplateController::class, 'index']);
        Route::get('/notifications/preview', [NotificationTemplateController::class, 'preview']);
        Route::post('/notifications/clear-logs', [NotificationTemplateController::class, 'clearLogs']);
        Route::get('/abandoned-carts', [AbandonedCartController::class, 'index']);
        Route::get('/abandoned-carts/export-excel', [AbandonedCartController::class, 'exportExcel']);

        Route::prefix('settings')->group(function () {
            Route::get('/', [SettingController::class, 'index']);
            Route::get('/analytics', [SettingController::class, 'showAnalytics']);
            Route::put('/analytics', [SettingController::class, 'updateAnalytics']);
            Route::get('/seller', [SettingController::class, 'showSeller']);
            Route::put('/seller', [SettingController::class, 'updateSeller']);
            Route::get('/sales-invoice', [SettingController::class, 'showSalesInvoice']);
            Route::put('/sales-invoice', [SettingController::class, 'updateSalesInvoice']);
            Route::get('/abandoned-cart', [SettingController::class, 'showAbandonedCart']);
            Route::put('/abandoned-cart', [SettingController::class, 'updateAbandonedCart']);
            Route::get('/part-cod', [SettingController::class, 'showPartCod']);
            Route::put('/part-cod', [SettingController::class, 'updatePartCod']);
            Route::get('/landing-hero', [SettingController::class, 'showLandingHero']);
            Route::put('/landing-hero', [SettingController::class, 'updateLandingHero']);
            Route::post('/landing-hero', [SettingController::class, 'updateLandingHero']);
            Route::get('/order-alerts', [SettingController::class, 'showOrderAlerts']);
            Route::put('/order-alerts', [SettingController::class, 'updateOrderAlerts']);
            Route::get('/shiprocket', [SettingController::class, 'showShiprocket']);
            Route::put('/shiprocket', [SettingController::class, 'updateShiprocket']);
            Route::get('/email', [SettingController::class, 'showEmail']);
            Route::put('/email', [SettingController::class, 'updateEmail']);
            Route::post('/email/test', [SettingController::class, 'sendTestEmail']);
            Route::put('/{key}', [SettingController::class, 'update']);
        });
    });

    // Order Routes
    Route::prefix('orders')->group(function () {
        Route::get('/', [OrderController::class, 'index']);            // List all orders for a user
        Route::get('/{id}', [OrderController::class, 'show']);         // Get details of a single order
        Route::post('/', [OrderController::class, 'store']);           // Create a new order
        Route::delete('/{id}', [OrderController::class, 'delete']);           // Create a new order
        Route::post('/payment-options', [OrderController::class, 'paymentOptions']); // Is Part COD available for this cart + pincode?
        Route::post('/{id}/update-status', [OrderController::class, 'statusUpdate']);
        Route::post('/{id}/verify-payment', [OrderController::class, 'verifyPayment']); // Razorpay signature check → paid
        Route::post('/{id}/resync-payment', [OrderController::class, 'resyncPayment']);
    });

    Route::prefix('returns')->group(function () {
        Route::post('/create', [ReturnRequestController::class, 'create']);            // List all orders for a user
        Route::post('/fetch', [ReturnRequestController::class, 'fetch']);            // Create a new order
        Route::delete('delete/{id}', [ReturnRequestController::class, 'delete']);           // Create a new order
        Route::post('/update/{id}', [ReturnRequestController::class, 'update']);
    });

    // Coupon Routes (customer validation only)
    Route::prefix('coupons')->group(function () {
        Route::post('/check', [CouponController::class, 'checkValidation']);
    });

    // Address Routes
    Route::prefix('address')->group(function () {
        Route::get('/', [AddressController::class, 'index']);          // List all addresses for a user
        Route::post('/register', [AddressController::class, 'store']);         // Add a new address
        Route::post('/update/{id}', [AddressController::class, 'update']);     // Update an address
        Route::delete('/{id}', [AddressController::class, 'destroy']); // Delete an address
    });


    // Razorpay Routes
    Route::prefix('razorpay')->group(function () {
        // Route::get('/', [AddressController::class, 'index']);          // List all addresses for a user
        Route::post('/register', [RazorpayController::class, 'createOrder']);         // Add a new address
        Route::get('/payment-status/{paymentId}', [RazorpayController::class, 'fetchPaymentStatus']);
        Route::get('/order-status/{orderId}', [RazorpayController::class, 'fetchOrderStatus']);        
    });

    Route::post('/payments', [PaymentController::class, 'store']);
});
Route::post('/razorpay/callback', [RazorpayController::class, 'handleCallback']);
Route::post('/razorpay/webhook', [RazorpayController::class, 'handleWebhook']);
Route::post('/delhivery/webhook', [ShipmentWebhookController::class, 'delhivery']);
Route::post('/shiprocket/webhook', [ShipmentWebhookController::class, 'shiprocket']);
