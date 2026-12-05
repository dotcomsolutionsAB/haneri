<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'razorpay' => [
        'key' => env('RAZORPAY_KEY'),
        'secret' => env('RAZORPAY_SECRET'),
        'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
    ],
    
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
    ],

    'recaptcha' => [
        // Google reCAPTCHA v3 (score-based). Site key is exposed via GET /api/site/config.
        'site_key' => env('RECAPTCHA_SITE_KEY'),
        'secret_key' => env('RECAPTCHA_SECRET_KEY'),
        'min_score' => env('RECAPTCHA_MIN_SCORE', 0.5),
    ],
    
    'firebase' => [
        'api_key' => env('FIREBASE_API_KEY'),
    ],

    'shiprocket' => [
        'base_url' => env('SHIPROCKET_BASE_URL', 'https://apiv2.shiprocket.in'),
        'email' => env('SHIPROCKET_EMAIL'),
        'password' => env('SHIPROCKET_PASSWORD'),
        'pickup_location' => env('SHIPROCKET_PICKUP_LOCATION'),
        'cargo_base_url' => env('SHIPROCKET_CARGO_BASE_URL', 'https://api.rocketbox.in/api'),
        'webhook_token' => env('SHIPROCKET_WEBHOOK_TOKEN'),
    ],

    'delhivery' => [
        'webhook_token' => env('DELHIVERY_WEBHOOK_TOKEN'),
    ],

    'whatsapp' => [
        'token' => env('WHATSAPP_ACCESS_TOKEN'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'business_account_id' => env('WHATSAPP_BUSINESS_ACCOUNT_ID'),
        'api_version' => env('WHATSAPP_API_VERSION', 'v22.0'),
        'otp_template' => env('WHATSAPP_OTP_TEMPLATE', 'haneri_otp'),
        'otp_language' => env('WHATSAPP_OTP_TEMPLATE_LANGUAGE', 'en'),
        'order_confirmed_template' => env('WHATSAPP_ORDER_CONFIRMED_TEMPLATE', 'haneri_order_confirmed_v2'),
        'order_ready_template' => env('WHATSAPP_ORDER_READY_TEMPLATE', 'haneri_order_ready_for_dispatch_v2'),
        'order_dispatched_template' => env('WHATSAPP_ORDER_DISPATCHED_TEMPLATE', 'haneri_order_dispatched_v4'),
        'order_ofd_template' => env('WHATSAPP_ORDER_OFD_TEMPLATE', 'haneri_order_out_for_delivery_v4'),
        'order_delivered_template' => env('WHATSAPP_ORDER_DELIVERED_TEMPLATE', 'haneri_order_delivered_v3'),
        'order_undelivered_template' => env('WHATSAPP_ORDER_UNDELIVERED_TEMPLATE', 'haneri_order_undelivered_v4'),
        'order_returned_template' => env('WHATSAPP_ORDER_RETURNED_TEMPLATE', 'haneri_order_returned_v3'),
        'order_cancelled_template' => env('WHATSAPP_ORDER_CANCELLED_TEMPLATE', 'haneri_order_cancelled_v3'),
        'order_refunded_template' => env('WHATSAPP_ORDER_REFUNDED_TEMPLATE', 'haneri_order_refunded_v3'),
        'payment_failed_template' => env('WHATSAPP_PAYMENT_FAILED_TEMPLATE', 'haneri_payment_failed_v2'),
        'refund_processed_template' => env('WHATSAPP_REFUND_PROCESSED_TEMPLATE', 'haneri_refund_processed_v2'),
        'installation_support_template' => env('WHATSAPP_INSTALLATION_SUPPORT_TEMPLATE', 'haneri_installation_support'),
        'checkout_incomplete_template' => env('WHATSAPP_CHECKOUT_INCOMPLETE_TEMPLATE', 'haneri_checkout_incomplete'),
        'cart_assistance_template' => env('WHATSAPP_CART_ASSISTANCE_TEMPLATE', 'haneri_cart_assistance'),
        'cart_coupon_template' => env('WHATSAPP_CART_COUPON_TEMPLATE', 'haneri_cart_offer'),
        'admin_order_template' => env('WHATSAPP_ADMIN_ORDER_TEMPLATE', 'haneri_admin_order_paid'),
    ],

    'smsalert' => [
        'api_key'      => env('SMSALERT_API_KEY'),
        'sender'      => env('SMSALERT_SENDER', 'HANERI'),
        'url'         => env('SMSALERT_URL', 'https://www.smsalert.co.in/api/push.json'),
        'otp_template' => env('SMSALERT_OTP_TEMPLATE', 'Your OTP is {#var#}. Do not share this code with anyone. Team Haneri'),
        'template_id' => env('SMSALERT_TEMPLATE_ID'),
        'entity_id'   => env('SMSALERT_ENTITY_ID'),
    ],

];
