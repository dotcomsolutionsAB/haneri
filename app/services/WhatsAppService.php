<?php

namespace App\services;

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

    /**
     * @param  array<int, array{name?:string,variant?:?string,qty?:int}>  $items
     */
    public static function sendOrderConfirmed(string $mobile, string $name, string $orderId, array $items, float $amount): bool
    {
        return self::sendUtility(
            (string) config('services.whatsapp.order_confirmed_template', 'haneri_order_confirmed'),
            $mobile,
            [self::name($name), $orderId, self::summarizeItems($items), self::money($amount)],
            $orderId,
            'order_confirmed',
            'order',
            $orderId
        );
    }

    public static function sendOrderDispatched(string $mobile, string $name, string $orderId, string $courier, string $tracking): bool
    {
        return self::sendUtility(
            (string) config('services.whatsapp.order_dispatched_template', 'haneri_order_dispatched'),
            $mobile,
            [self::name($name), $orderId, self::param($courier, 'Courier'), self::param($tracking, 'Tracking pending')],
            $orderId,
            'order_dispatched',
            'order',
            $orderId
        );
    }

    public static function sendOrderOutForDelivery(string $mobile, string $name, string $orderId, string $courier, string $tracking): bool
    {
        return self::sendUtility(
            (string) config('services.whatsapp.order_ofd_template', 'haneri_order_out_for_delivery'),
            $mobile,
            [self::name($name), $orderId, self::param($courier, 'Courier'), self::param($tracking, 'Tracking pending')],
            $orderId,
            'order_out_for_delivery',
            'order',
            $orderId
        );
    }

    public static function sendOrderDelivered(string $mobile, string $name, string $orderId, string $courier, string $tracking): bool
    {
        return self::sendUtility(
            (string) config('services.whatsapp.order_delivered_template', 'haneri_order_delivered'),
            $mobile,
            [self::name($name), $orderId, self::param($courier, 'Courier'), self::param($tracking, 'Tracking pending')],
            $orderId,
            'order_delivered',
            'order',
            $orderId
        );
    }

    public static function sendOrderUndelivered(string $mobile, string $name, string $orderId, string $carrierStatus, string $tracking): bool
    {
        return self::sendUtility(
            (string) config('services.whatsapp.order_undelivered_template', 'haneri_order_undelivered'),
            $mobile,
            [self::name($name), $orderId, self::param($carrierStatus, 'Delivery attempted'), self::param($tracking, 'Tracking pending')],
            $orderId,
            'order_undelivered',
            'order',
            $orderId
        );
    }

    public static function sendOrderReturned(string $mobile, string $name, string $orderId, string $courier, string $tracking): bool
    {
        return self::sendUtility(
            (string) config('services.whatsapp.order_returned_template', 'haneri_order_returned'),
            $mobile,
            [self::name($name), $orderId, self::param($courier, 'Courier'), self::param($tracking, 'Tracking pending')],
            $orderId,
            'order_returned',
            'order',
            $orderId
        );
    }

    public static function sendOrderCancelled(string $mobile, string $name, string $orderId, string $note = 'If you paid online, any eligible refund will be processed shortly.'): bool
    {
        return self::sendUtility(
            (string) config('services.whatsapp.order_cancelled_template', 'haneri_order_cancelled'),
            $mobile,
            [self::name($name), $orderId, self::param($note, 'If you paid online, any eligible refund will be processed shortly.')],
            $orderId,
            'order_cancelled',
            'order',
            $orderId
        );
    }

    public static function sendOrderRefunded(string $mobile, string $name, string $orderId, float $amount): bool
    {
        return self::sendUtility(
            (string) config('services.whatsapp.order_refunded_template', 'haneri_order_refunded'),
            $mobile,
            [self::name($name), self::money($amount), $orderId],
            $orderId,
            'order_refunded',
            'order',
            $orderId
        );
    }

    public static function sendPaymentFailed(string $mobile, string $name, string $orderId, float $amount): bool
    {
        return self::sendUtility(
            (string) config('services.whatsapp.payment_failed_template', 'haneri_payment_failed'),
            $mobile,
            [self::name($name), self::money($amount), $orderId],
            $orderId,
            'payment_failed',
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
        string $carrierStatus = ''
    ): bool {
        return match ($milestone) {
            'dispatched' => self::sendOrderDispatched($mobile, $name, $orderId, $courier, $tracking),
            'out_for_delivery' => self::sendOrderOutForDelivery($mobile, $name, $orderId, $courier, $tracking),
            'delivered' => self::sendOrderDelivered($mobile, $name, $orderId, $courier, $tracking),
            'undelivered' => self::sendOrderUndelivered($mobile, $name, $orderId, $carrierStatus, $tracking),
            'returned' => self::sendOrderReturned($mobile, $name, $orderId, $courier, $tracking),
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
        float $amount
    ): bool {
        return self::sendUtility(
            (string) config('services.whatsapp.admin_order_template', 'haneri_admin_order_paid'),
            $mobile,
            [
                self::name($adminName),
                $orderId,
                self::param($customer, 'Customer'),
                self::summarizeItems($items),
                self::money($amount),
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
        if ($to === '') {
            self::logAttempt($mobile, 'failed', [
                'template' => $template,
                'purpose' => $purpose,
                'error_message' => 'Empty or invalid mobile number.',
                'related_type' => $relatedType,
                'related_id' => $relatedId,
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
                'related_type' => $relatedType,
                'related_id' => $relatedId,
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

        if ($token === '' || $phoneNumberId === '') {
            self::logAttempt($to !== '' ? $to : $mobile, 'skipped', [
                'template' => $template,
                'purpose' => $purpose,
                'error_message' => 'WHATSAPP_ACCESS_TOKEN or WHATSAPP_PHONE_NUMBER_ID is not set.',
                'related_type' => $relatedType,
                'related_id' => $relatedId,
            ]);

            return false;
        }

        if ($to === '' || ! preg_match('/^91[6-9]\d{9}$/', $to)) {
            self::logAttempt($to !== '' ? $to : $mobile, 'failed', [
                'template' => $template,
                'purpose' => $purpose,
                'error_message' => 'Mobile must be a valid Indian number (10 digits, or 91/0 prefixed). Got: '.$mobile,
                'related_type' => $relatedType,
                'related_id' => $relatedId,
                'metadata' => ['raw_mobile' => $mobile, 'normalized' => $to],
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
                    'related_type' => $relatedType,
                    'related_id' => $relatedId,
                    'metadata' => ['raw_mobile' => $mobile],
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
                'related_type' => $relatedType,
                'related_id' => $relatedId,
                'metadata' => [
                    'raw_mobile' => $mobile,
                    'http_status' => $response->status(),
                    'response' => self::truncate($response->body()),
                ],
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
                'related_type' => $relatedType,
                'related_id' => $relatedId,
                'metadata' => ['raw_mobile' => $mobile],
            ]);

            return false;
        }
    }

    /**
     * @param  array{
     *   template?: string|null,
     *   purpose?: string|null,
     *   provider_message_id?: string|null,
     *   error_message?: string|null,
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
