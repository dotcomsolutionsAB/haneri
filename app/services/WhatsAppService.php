<?php

namespace App\services;

use App\Models\OrderModel;
use App\Models\WhatsAppLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppService
{
    /**
     * Send the same OTP on the approved WhatsApp authentication template.
     * A missing setup or a Meta error does not affect the SMS send.
     */
    public static function sendOtp(string $mobile, string $otp): bool
    {
        $template = (string) config('services.whatsapp.otp_template', 'haneri_otp');
        $language = (string) config('services.whatsapp.otp_language', 'en');

        return self::deliver(
            $mobile,
            $template,
            $language,
            [$otp],
            $otp,
            'otp'
        );
    }

    /** Order total for a message. Part COD also says what was paid and what is due at the door. */
    public static function orderAmount(\App\Models\OrderModel $order): string
    {
        $total = self::money((float) $order->total_amount);

        return $order->isPartCod()
            ? $total.' (paid '.self::money((float) $order->advance_amount)
                .', due on delivery '.self::money((float) $order->balance_amount).')'
            : $total;
    }

    /**
     * @param  array<int, array{name?:string,variant?:?string,qty?:int}>  $items
     */
    public static function sendOrderConfirmed(string $mobile, string $name, string $orderId, array $items, float|string $amount, string $accessToken): bool
    {
        return self::sendUtility(
            (string) config('services.whatsapp.order_confirmed_template', 'haneri_order_confirmed_v2'),
            $mobile,
            [self::name($name), $orderId, self::summarizeItems($items), is_string($amount) ? $amount : self::money($amount)],
            $accessToken,
            'order_confirmed',
            'order',
            $orderId
        );
    }

    public static function sendOrderDispatched(string $mobile, string $name, string $orderId, string $products, string $courier, string $tracking, string $accessToken): bool
    {
        return self::sendUtility(
            (string) config('services.whatsapp.order_dispatched_template', 'haneri_order_dispatched_v4'),
            $mobile,
            [self::name($name), $orderId, self::param($products, 'Your Haneri products'), self::param($courier, 'Courier'), self::param($tracking, 'Tracking pending')],
            $accessToken,
            'order_dispatched',
            'order',
            $orderId
        );
    }

    public static function sendOrderOutForDelivery(string $mobile, string $name, string $orderId, string $products, string $courier, string $tracking, string $accessToken): bool
    {
        return self::sendUtility(
            (string) config('services.whatsapp.order_ofd_template', 'haneri_order_out_for_delivery_v4'),
            $mobile,
            [self::name($name), $orderId, self::param($products, 'Your Haneri products'), self::param($courier, 'Courier'), self::param($tracking, 'Tracking pending')],
            $accessToken,
            'order_out_for_delivery',
            'order',
            $orderId
        );
    }

    public static function sendOrderDelivered(string $mobile, string $name, string $orderId, string $products, string $courier, string $tracking, string $accessToken): bool
    {
        return self::sendUtility(
            (string) config('services.whatsapp.order_delivered_template', 'haneri_order_delivered_v3'),
            $mobile,
            [self::name($name), $orderId, self::param($products, 'Your Haneri products'), self::param($courier, 'Courier'), self::param($tracking, 'Tracking pending')],
            $accessToken,
            'order_delivered',
            'order',
            $orderId
        );
    }

    public static function sendOrderUndelivered(string $mobile, string $name, string $orderId, string $products, string $carrierStatus, string $tracking, string $accessToken): bool
    {
        return self::sendUtility(
            (string) config('services.whatsapp.order_undelivered_template', 'haneri_order_undelivered_v4'),
            $mobile,
            [self::name($name), $orderId, self::param($products, 'Your Haneri products'), self::param($carrierStatus, 'Delivery attempted'), self::param($tracking, 'Tracking pending')],
            $accessToken,
            'order_undelivered',
            'order',
            $orderId
        );
    }

    public static function sendOrderReturned(string $mobile, string $name, string $orderId, string $products, string $courier, string $tracking, string $accessToken): bool
    {
        return self::sendUtility(
            (string) config('services.whatsapp.order_returned_template', 'haneri_order_returned_v3'),
            $mobile,
            [self::name($name), $orderId, self::param($products, 'Your Haneri products'), self::param($courier, 'Courier'), self::param($tracking, 'Tracking pending')],
            $accessToken,
            'order_returned',
            'order',
            $orderId
        );
    }

    public static function sendOrderCancelled(string $mobile, string $name, string $orderId, string $products, string $accessToken, string $note = 'If you paid online, any eligible refund will be processed shortly.'): bool
    {
        return self::sendUtility(
            (string) config('services.whatsapp.order_cancelled_template', 'haneri_order_cancelled_v3'),
            $mobile,
            [self::name($name), $orderId, self::param($products, 'Your Haneri products'), self::param($note, 'If you paid online, any eligible refund will be processed shortly.')],
            $accessToken,
            'order_cancelled',
            'order',
            $orderId
        );
    }

    public static function sendOrderRefunded(string $mobile, string $name, string $orderId, string $products, float $amount, string $accessToken): bool
    {
        return self::sendUtility(
            (string) config('services.whatsapp.order_refunded_template', 'haneri_order_refunded_v3'),
            $mobile,
            [self::name($name), self::money($amount), $orderId, self::param($products, 'Your Haneri products')],
            $accessToken,
            'order_refunded',
            'order',
            $orderId
        );
    }

    public static function sendPaymentFailed(string $mobile, string $name, string $orderId, float $amount, string $accessToken): bool
    {
        return self::sendUtility(
            (string) config('services.whatsapp.payment_failed_template', 'haneri_payment_failed_v2'),
            $mobile,
            [self::name($name), self::money($amount), $orderId],
            $accessToken,
            'payment_failed',
            'order',
            $orderId
        );
    }

    /**
     * AWB generated / manifested, before the courier has picked the parcel up.
     */
    public static function sendOrderReadyForDispatch(string $mobile, string $name, string $orderId, string $products, string $courier, string $tracking, string $accessToken): bool
    {
        return self::sendUtility(
            (string) config('services.whatsapp.order_ready_template', 'haneri_order_ready_for_dispatch_v2'),
            $mobile,
            [self::name($name), $orderId, self::param($products, 'Your Haneri products'), self::param($courier, 'Courier'), self::param($tracking, 'Tracking pending')],
            $accessToken,
            'order_ready_for_dispatch',
            'order',
            $orderId
        );
    }

    public static function sendRefundProcessed(string $mobile, string $name, string $orderId, string $products, float $amount, string $reference, string $accessToken): bool
    {
        return self::sendUtility(
            (string) config('services.whatsapp.refund_processed_template', 'haneri_refund_processed_v2'),
            $mobile,
            [self::name($name), self::money($amount), $orderId, self::param($products, 'Your Haneri products'), self::param($reference, 'Refund reference pending')],
            $accessToken,
            'refund_processed',
            'order',
            $orderId
        );
    }

    /**
     * Cart reminder at 24 hours. No coupon: the discount only goes out at 48 hours.
     *
     * @param  array<int, array{name?:string,variant?:?string,qty?:int}>  $items
     */
    public static function sendCartAssistance(string $mobile, string $name, array $items, string $restoreToken): bool
    {
        $restoreToken = self::param($restoreToken, '');
        if ($restoreToken === '') {
            return false;
        }

        return self::sendUtility(
            (string) config('services.whatsapp.cart_assistance_template', 'haneri_cart_assistance'),
            $mobile,
            [self::name($name), self::summarizeItems($items)],
            $restoreToken,
            'cart_assistance',
            'cart_restore',
            $restoreToken
        );
    }

    public static function sendInstallationSupport(string $mobile, string $name, string $orderId, string $products): bool
    {
        return self::sendUtility(
            (string) config('services.whatsapp.installation_support_template', 'haneri_installation_support'),
            $mobile,
            [self::name($name), $orderId, self::param($products, 'your Haneri fan')],
            // The template's "Contact support" button is a static URL with no {{1}},
            // so sending a button parameter makes Meta reject it (param count mismatch).
            '',
            'installation_support',
            'order',
            $orderId
        );
    }

    public static function sendShipmentMilestone(
        string $milestone,
        string $mobile,
        string $name,
        string $orderId,
        string $courier,
        string $tracking,
        string $accessToken,
        string $carrierStatus = '',
        string $products = ''
    ): bool {
        return match ($milestone) {
            'ready_for_dispatch' => self::sendOrderReadyForDispatch($mobile, $name, $orderId, $products, $courier, $tracking, $accessToken),
            'dispatched' => self::sendOrderDispatched($mobile, $name, $orderId, $products, $courier, $tracking, $accessToken),
            'out_for_delivery' => self::sendOrderOutForDelivery($mobile, $name, $orderId, $products, $courier, $tracking, $accessToken),
            'delivered' => self::sendOrderDelivered($mobile, $name, $orderId, $products, $courier, $tracking, $accessToken),
            'undelivered' => self::sendOrderUndelivered($mobile, $name, $orderId, $products, $carrierStatus, $tracking, $accessToken),
            'returned' => self::sendOrderReturned($mobile, $name, $orderId, $products, $courier, $tracking, $accessToken),
            default => false,
        };
    }

    /**
     * @param  array<int, array{name?:string,variant?:?string,qty?:int}>  $items
     */
    public static function sendCheckoutIncomplete(string $mobile, string $name, array $items, string $restoreToken): bool
    {
        $restoreToken = self::param($restoreToken, '');
        if ($restoreToken === '') {
            return false;
        }

        return self::sendUtility(
            (string) config('services.whatsapp.checkout_incomplete_template', 'haneri_checkout_incomplete'),
            $mobile,
            [self::name($name), self::summarizeItems($items)],
            $restoreToken,
            'checkout_incomplete',
            'cart_restore',
            $restoreToken
        );
    }

    /**
     * One-day cart reminder. The coupon is part of this template, so it is only
     * sent with the second email.
     *
     * @param  array<int, array{name?:string,variant?:?string,qty?:int}>  $items
     */
    public static function sendCartCoupon(
        string $mobile,
        string $name,
        array $items,
        string $code,
        string $discount,
        string $expires,
        string $restoreToken
    ): bool {
        $restoreToken = self::param($restoreToken, '');
        $code = self::param($code, '');
        if ($restoreToken === '' || $code === '') {
            return false;
        }

        return self::sendUtility(
            (string) config('services.whatsapp.cart_coupon_template', 'haneri_cart_offer'),
            $mobile,
            [
                self::name($name),
                self::summarizeItems($items),
                $code,
                self::param($discount, 'Discount'),
                self::param($expires, 'Soon'),
            ],
            $restoreToken,
            'cart_coupon',
            'cart_restore',
            $restoreToken
        );
    }

    /**
     * Paid-order alert for a mobile saved in the admin panel.
     *
     * @param  array<int, array{name?:string,variant?:?string,qty?:int}>  $items
     */
    public static function sendAdminOrderPaid(
        string $mobile,
        string $adminName,
        string $orderId,
        string $customer,
        array $items,
        float|string $amount
    ): bool {
        return self::sendUtility(
            (string) config('services.whatsapp.admin_order_template', 'haneri_admin_order_paid'),
            $mobile,
            [
                self::name($adminName),
                $orderId,
                self::param($customer, 'Customer'),
                self::summarizeItems($items),
                is_string($amount) ? $amount : self::money($amount),
            ],
            $orderId,
            'admin_order_paid',
            'order',
            $orderId
        );
    }

    /**
     * @param  array<int, array{name?:string,variant?:?string,qty?:int}>  $items
     */
    public static function summarizeItems(array $items): string
    {
        $parts = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $label = trim((string) ($item['name'] ?? 'Item'));
            $variant = trim((string) ($item['variant'] ?? ''));
            if ($variant !== '') {
                $label .= ' ('.$variant.')';
            }
            $qty = max(1, (int) ($item['qty'] ?? 1));
            $parts[] = $label.' x '.$qty;
        }

        return self::param(implode(', ', $parts), 'Your items');
    }

    /**
     * Product names with variant and quantity for order-level messages,
     * e.g. "FengShui Ceiling Fan (Espresso Walnut) x 2, Aura Fan x 1".
     */
    public static function orderProducts(OrderModel $order): string
    {
        $order->loadMissing(['items.product', 'items.variant']);

        $items = $order->items->map(function ($it) {
            $vType = optional($it->variant)->variant_type;
            $vValue = optional($it->variant)->optionLabel();

            return [
                'name' => optional($it->product)->name ?? ('Product #'.$it->product_id),
                'variant' => $vValue ? ($vType ? $vType.': '.$vValue : $vValue) : null,
                'qty' => (int) $it->quantity,
            ];
        })->all();

        return self::summarizeItems($items);
    }

    public static function money(float $amount): string
    {
        return '₹'.number_format($amount, 2);
    }

    /**
     * Normalize Indian mobiles for Meta WhatsApp Cloud API.
     * Accepts 10-digit, 0-prefixed, +91 / 91-prefixed numbers and returns digits only
     * with country code 91 (e.g. 919876543210).
     */
    public static function toWhatsAppRecipient(string $mobile): string
    {
        $digits = preg_replace('/\D/', '', $mobile) ?? '';
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            return $digits;
        }
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }
        // Accidentally stored as 9191XXXXXXXX
        if (strlen($digits) === 14 && str_starts_with($digits, '9191')) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 10 && preg_match('/^[6-9]\d{9}$/', $digits) === 1) {
            return '91'.$digits;
        }

        return $digits;
    }

    /**
     * @param  array<int, string>  $body
     */
    private static function sendUtility(
        string $template,
        string $mobile,
        array $body,
        string $button,
        string $purpose,
        ?string $relatedType = null,
        string|int|null $relatedId = null
    ): bool {
        $to = self::toWhatsAppRecipient($mobile);
        $preview = self::buildMessagePreview($purpose, $body, $button);
        if ($to === '') {
            self::logAttempt($mobile, 'failed', [
                'template' => $template,
                'purpose' => $purpose,
                'error_message' => 'Empty or invalid mobile number.',
                'message_preview' => $preview,
                'related_type' => $relatedType,
                'related_id' => $relatedId,
                'metadata' => [
                    'body_params' => array_values($body),
                    'button_param' => $button !== '' ? $button : null,
                ],
            ]);

            return false;
        }

        if (! self::templateApproved($template)) {
            $message = 'Template not approved in Meta (or WHATSAPP_BUSINESS_ACCOUNT_ID / token missing).';
            Log::info('WhatsApp template skipped until Meta approves it', [
                'template' => $template,
                'mobile' => $to,
            ]);
            self::logAttempt($to, 'skipped', [
                'template' => $template,
                'purpose' => $purpose,
                'error_message' => $message,
                'message_preview' => $preview,
                'related_type' => $relatedType,
                'related_id' => $relatedId,
                'metadata' => [
                    'body_params' => array_values($body),
                    'button_param' => $button !== '' ? $button : null,
                ],
            ]);

            return false;
        }

        return self::deliver(
            $mobile,
            $template,
            (string) config('services.whatsapp.otp_language', 'en'),
            $body,
            $button,
            $purpose,
            $relatedType,
            $relatedId
        );
    }

    private static function templateApproved(string $template): bool
    {
        $token = (string) config('services.whatsapp.token');
        $accountId = (string) config('services.whatsapp.business_account_id');
        if ($token === '' || $accountId === '' || $template === '') {
            return false;
        }

        $version = trim((string) config('services.whatsapp.api_version', 'v22.0'), '/');

        return (bool) Cache::remember('whatsapp.template.'.$template, 600, function () use ($token, $accountId, $version, $template) {
            try {
                $response = Http::withToken($token)
                    ->timeout(15)
                    ->get("https://graph.facebook.com/{$version}/{$accountId}/message_templates", [
                        'name' => $template,
                        'fields' => 'name,status',
                    ]);
            } catch (\Throwable $e) {
                Log::warning('WhatsApp template status check failed: '.$e->getMessage(), ['template' => $template]);

                return false;
            }

            if (! $response->successful()) {
                return false;
            }

            foreach ((array) $response->json('data') as $row) {
                if (is_array($row) && ($row['name'] ?? '') === $template && ($row['status'] ?? '') === 'APPROVED') {
                    return true;
                }
            }

            return false;
        });
    }

    /**
     * @param  array<int, string>  $body
     */
    private static function deliver(
        string $mobile,
        string $template,
        string $language,
        array $body,
        ?string $button,
        string $purpose = 'utility',
        ?string $relatedType = null,
        string|int|null $relatedId = null
    ): bool {
        $token = (string) config('services.whatsapp.token');
        $phoneNumberId = (string) config('services.whatsapp.phone_number_id');
        $version = trim((string) config('services.whatsapp.api_version', 'v22.0'), '/');
        $to = self::toWhatsAppRecipient($mobile);
        $preview = self::buildMessagePreview($purpose, $body, $button);
        $previewMeta = [
            'raw_mobile' => $mobile,
            'body_params' => array_values($body),
            'button_param' => ($button !== null && $button !== '') ? $button : null,
        ];

        if ($token === '' || $phoneNumberId === '') {
            self::logAttempt($to !== '' ? $to : $mobile, 'skipped', [
                'template' => $template,
                'purpose' => $purpose,
                'error_message' => 'WHATSAPP_ACCESS_TOKEN or WHATSAPP_PHONE_NUMBER_ID is not set.',
                'message_preview' => $preview,
                'related_type' => $relatedType,
                'related_id' => $relatedId,
                'metadata' => $previewMeta,
            ]);

            return false;
        }

        if ($to === '' || ! preg_match('/^91[6-9]\d{9}$/', $to)) {
            self::logAttempt($to !== '' ? $to : $mobile, 'failed', [
                'template' => $template,
                'purpose' => $purpose,
                'error_message' => 'Mobile must be a valid Indian number (10 digits, or 91/0 prefixed). Got: '.$mobile,
                'message_preview' => $preview,
                'related_type' => $relatedType,
                'related_id' => $relatedId,
                'metadata' => array_merge($previewMeta, ['normalized' => $to]),
            ]);

            return false;
        }

        $parameters = [];
        foreach ($body as $value) {
            $parameters[] = ['type' => 'text', 'text' => self::param((string) $value, '-')];
        }

        $components = [
            ['type' => 'body', 'parameters' => $parameters],
        ];
        if ($button !== null && $button !== '') {
            $components[] = [
                'type' => 'button',
                'sub_type' => 'url',
                'index' => '0',
                'parameters' => [
                    ['type' => 'text', 'text' => self::param($button, '-')],
                ],
            ];
        }

        try {
            $response = Http::withToken($token)
                ->timeout(15)
                ->post("https://graph.facebook.com/{$version}/{$phoneNumberId}/messages", [
                    'messaging_product' => 'whatsapp',
                    'to' => $to,
                    'type' => 'template',
                    'template' => [
                        'name' => $template,
                        'language' => ['code' => $language !== '' ? $language : 'en'],
                        'components' => $components,
                    ],
                ]);

            if ($response->successful()) {
                $messageId = (string) data_get($response->json(), 'messages.0.id', '');
                self::logAttempt($to, 'sent', [
                    'template' => $template,
                    'purpose' => $purpose,
                    'provider_message_id' => $messageId !== '' ? $messageId : null,
                    'message_preview' => $preview,
                    'related_type' => $relatedType,
                    'related_id' => $relatedId,
                    'metadata' => $previewMeta,
                ]);

                return true;
            }

            $error = self::extractMetaError($response->body())
                ?: ('HTTP '.$response->status().': '.$response->body());
            Log::warning('WhatsApp template send failed', [
                'template' => $template,
                'status' => $response->status(),
                'body' => $response->body(),
                'mobile' => $to,
            ]);
            self::logAttempt($to, 'failed', [
                'template' => $template,
                'purpose' => $purpose,
                'error_message' => $error,
                'message_preview' => $preview,
                'related_type' => $relatedType,
                'related_id' => $relatedId,
                'metadata' => array_merge($previewMeta, [
                    'http_status' => $response->status(),
                    'response' => self::truncate($response->body()),
                ]),
            ]);

            return false;
        } catch (\Throwable $e) {
            Log::error('WhatsApp template exception: '.$e->getMessage(), [
                'template' => $template,
                'mobile' => $to,
            ]);
            self::logAttempt($to, 'failed', [
                'template' => $template,
                'purpose' => $purpose,
                'error_message' => $e->getMessage(),
                'message_preview' => $preview,
                'related_type' => $relatedType,
                'related_id' => $relatedId,
                'metadata' => $previewMeta,
            ]);

            return false;
        }
    }

    /**
     * Render the customer-facing text that Meta would send for this template.
     *
     * @param  array<int, string>  $body
     */
    private static function buildMessagePreview(string $purpose, array $body, ?string $button): string
    {
        $patterns = [
            'otp' => '{{1}} is your verification code. For your security, do not share this code.',
            'order_confirmed' => 'Hi {{1}}, your Haneri order #{{2}} for {{3}} (Total: {{4}}) is confirmed. Thank you for shopping with Haneri. We will notify you once your order is ready for dispatch.',
            'order_dispatched' => 'Hi {{1}}, your Haneri order #{{2}} for {{3}} has been dispatched via {{4}}. Tracking AWB: {{5}}. Track your shipment using the link below.',
            'order_out_for_delivery' => 'Hi {{1}}, your Haneri order #{{2}} for {{3}} is out for delivery today with {{4}} (AWB: {{5}}). Please keep your phone reachable for the courier.',
            'order_delivered' => 'Hi {{1}}, your Haneri order #{{2}} for {{3}} has been delivered by {{4}} (AWB: {{5}}). Thank you for shopping with Haneri.',
            'order_undelivered' => 'Hi {{1}}, a delivery attempt for your Haneri order #{{2}} ({{3}}) was unsuccessful ({{4}}). Tracking AWB: {{5}}. The courier will attempt delivery again.',
            'order_returned' => 'Hi {{1}}, your Haneri order #{{2}} for {{3}} is being returned to origin by {{4}} (AWB: {{5}}). Please contact Haneri support if you still need it delivered.',
            'order_cancelled' => 'Hi {{1}}, your Haneri order #{{2}} for {{3}} has been cancelled. {{4}} Please reach out to Haneri support if you need any help.',
            'order_refunded' => 'Hi {{1}}, a refund of Rs. {{2}} for your Haneri order #{{3}} ({{4}}) has been initiated. Please allow 5-7 business days for it to reflect in your original payment method.',
            'payment_failed' => 'Hi {{1}}, your payment of Rs. {{2}} for Haneri order #{{3}} could not be completed. You can retry payment anytime from your Haneri account.',
            'checkout_incomplete' => 'Hi {{1}}, you left {{2}} in your Haneri cart. Complete your checkout whenever you are ready.',
            'cart_coupon' => 'Hi {{1}}, your cart ({{2}}) is still waiting. Use code {{3}} for {{4}} off (valid until {{5}}).',
            'order_ready_for_dispatch' => 'Hi {{1}}, your Haneri order #{{2}} for {{3}} is ready and awaiting collection by {{4}}. AWB: {{5}}. Tracking updates will become available once the courier processes your shipment.',
            'refund_processed' => 'Hi {{1}}, your refund of Rs. {{2}} for Haneri order #{{3}} ({{4}}) has been processed. Refund reference: {{5}}. The amount will reflect in your account as per your payment provider\'s processing timeline.',
            'cart_assistance' => 'Hi {{1}}, still considering {{2}}? If you have questions about product features or choosing the right fan, our team is here to help. Resume your purchase whenever you are ready.',
            'installation_support' => 'Hi {{1}}, we hope you have received your new Haneri fan! For order #{{2}} ({{3}}), for assistance with installation, product setup or any other queries, please connect with our customer support team. We are happy to help!',
            'admin_order_paid' => 'New paid order #{{1}} from {{2}} ({{3}}): {{4}} — Total {{5}}.',
        ];

        $values = array_values(array_map(
            static fn ($value) => self::param((string) $value, '-'),
            $body
        ));

        if (isset($patterns[$purpose])) {
            $text = $patterns[$purpose];
            foreach ($values as $index => $value) {
                $text = str_replace('{{'.($index + 1).'}}', $value, $text);
            }
        } else {
            $text = implode(' · ', array_filter($values, static fn ($value) => $value !== '' && $value !== '-'));
            if ($text === '') {
                $text = '(No body parameters)';
            }
        }

        $button = $button !== null ? trim($button) : '';
        if ($purpose === 'installation_support') {
            $text .= "\n\nContact support: https://haneri.com/contact";
        } elseif ($button !== '') {
            $buttonLine = match ($purpose) {
                'otp' => 'Copy code: '.$button,
                'order_dispatched', 'order_out_for_delivery', 'order_undelivered' => 'Track order: https://haneri.com/track/'.$button,
                'checkout_incomplete', 'cart_coupon', 'cart_assistance' => 'Open cart: https://haneri.com/cart?restore='.$button,
                'installation_support' => 'Contact support: https://haneri.com/contact',
                'admin_order_paid' => 'Open order: https://haneri.com/admin/orders/'.$button,
                default => 'Open link: https://haneri.com/orders/access?token='.$button,
            };
            $text .= "\n\n".$buttonLine;
        }

        return $text;
    }

    /**
     * @param  array{
     *   template?: string|null,
     *   purpose?: string|null,
     *   provider_message_id?: string|null,
     *   error_message?: string|null,
     *   message_preview?: string|null,
     *   related_type?: string|null,
     *   related_id?: string|int|null,
     *   metadata?: array<string, mixed>|null
     * }  $options
     */
    private static function logAttempt(string $recipientMobile, string $status, array $options = []): void
    {
        try {
            WhatsAppLog::record($recipientMobile !== '' ? $recipientMobile : 'unknown', $status, $options);
        } catch (\Throwable $e) {
            Log::warning('WhatsAppLog write failed: '.$e->getMessage());
        }
    }

    private static function extractMetaError(string $body): ?string
    {
        $json = json_decode($body, true);
        if (! is_array($json)) {
            return null;
        }
        $message = data_get($json, 'error.message');
        $code = data_get($json, 'error.code');
        $details = data_get($json, 'error.error_data.details')
            ?: data_get($json, 'error.error_user_msg');
        if (! is_string($message) || $message === '') {
            return null;
        }
        $parts = [$message];
        if ($code !== null && $code !== '') {
            array_unshift($parts, 'Meta #'.$code);
        }
        if (is_string($details) && $details !== '') {
            $parts[] = $details;
        }

        return implode(' — ', $parts);
    }

    private static function truncate(string $value, int $max = 2000): string
    {
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max).'…' : $value;
    }

    private static function name(string $name): string
    {
        return self::param($name, 'Customer');
    }

    private static function param(string $value, string $fallback): string
    {
        $value = trim((string) preg_replace('/\s+/', ' ', str_replace(["\r", "\n", "\t"], ' ', $value)));
        if ($value === '') {
            return $fallback;
        }

        return mb_substr($value, 0, 200);
    }
}
