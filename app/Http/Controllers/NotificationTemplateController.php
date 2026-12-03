<?php

namespace App\Http\Controllers;

use App\Mail\AbandonedCartMail;
use App\Mail\ContactFormSubmittedMail;
use App\Mail\NewWebsiteOrderMail;
use App\Mail\OrderPlacedMail;
use App\Mail\OrderStatusUpdate;
use App\Mail\PasswordResetMail;
use App\Mail\QuotationMail;
use App\Mail\ShipmentMilestoneMail;
use App\Mail\UserRegisteredMail;
use App\Mail\WelcomeUserMail;
use App\Models\EmailLog;
use App\Models\WhatsAppLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class NotificationTemplateController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Notification templates fetched successfully.',
            'data' => [
                'whatsapp' => $this->whatsappTemplates(),
                'email' => $this->emailTemplates(),
            ],
        ]);
    }

    public function clearLogs(Request $request): JsonResponse
    {
        $data = $request->validate([
            'channel' => 'required|in:email,whatsapp,all',
        ]);

        $channel = $data['channel'];
        $deleted = ['email' => 0, 'whatsapp' => 0];

        if ($channel === 'email' || $channel === 'all') {
            $deleted['email'] = EmailLog::query()->delete();
        }

        if ($channel === 'whatsapp' || $channel === 'all') {
            $deleted['whatsapp'] = WhatsAppLog::query()->delete();
        }

        $total = $deleted['email'] + $deleted['whatsapp'];

        return response()->json([
            'success' => true,
            'message' => "Cleared {$total} log " . ($total === 1 ? 'entry' : 'entries') . '.',
            'data' => $deleted,
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function whatsappTemplates(): array
    {
        $definitions = [
            [
                'key' => 'otp',
                'name' => (string) config('services.whatsapp.otp_template', 'haneri_otp'),
                'title' => 'Login & Verification OTP',
                'trigger' => 'Customer requests an OTP to sign in or verify mobile',
                'audience' => 'Customer',
                'category' => 'AUTHENTICATION',
            ],
            [
                'key' => 'order_confirmed',
                'name' => (string) config('services.whatsapp.order_confirmed_template', 'haneri_order_confirmed'),
                'title' => 'Order Confirmed',
                'trigger' => 'Order payment is verified via Razorpay checkout or webhook',
                'audience' => 'Customer',
                'category' => 'UTILITY',
            ],
            [
                'key' => 'order_dispatched',
                'name' => (string) config('services.whatsapp.order_dispatched_template', 'haneri_order_dispatched'),
                'title' => 'Order Dispatched',
                'trigger' => 'AWB status updates to Picked Up / In Transit / Shipped',
                'audience' => 'Customer',
                'category' => 'UTILITY',
            ],
            [
                'key' => 'order_out_for_delivery',
                'name' => (string) config('services.whatsapp.order_ofd_template', 'haneri_order_out_for_delivery'),
                'title' => 'Out for Delivery',
                'trigger' => 'AWB status updates to Out for Delivery (OFD)',
                'audience' => 'Customer',
                'category' => 'UTILITY',
            ],
            [
                'key' => 'order_delivered',
                'name' => (string) config('services.whatsapp.order_delivered_template', 'haneri_order_delivered'),
                'title' => 'Order Delivered',
                'trigger' => 'AWB status updates to Delivered',
                'audience' => 'Customer',
                'category' => 'UTILITY',
            ],
            [
                'key' => 'order_undelivered',
                'name' => (string) config('services.whatsapp.order_undelivered_template', 'haneri_order_undelivered'),
                'title' => 'Delivery Attempt Failed',
                'trigger' => 'AWB status updates to Undelivered / Consignee Unavailable',
                'audience' => 'Customer',
                'category' => 'UTILITY',
            ],
            [
                'key' => 'order_returned',
                'name' => (string) config('services.whatsapp.order_returned_template', 'haneri_order_returned'),
                'title' => 'Order Returned to Origin',
                'trigger' => 'AWB status updates to RTO / Returned to Seller',
                'audience' => 'Customer',
                'category' => 'UTILITY',
            ],
            [
                'key' => 'checkout_incomplete',
                'name' => (string) config('services.whatsapp.checkout_incomplete_template', 'haneri_checkout_incomplete'),
                'title' => 'Abandoned Cart Reminder (1st)',
                'trigger' => 'Cart left inactive for 1 hour',
                'audience' => 'Customer',
                'category' => 'UTILITY',
            ],
            [
                'key' => 'cart_coupon',
                'name' => (string) config('services.whatsapp.cart_coupon_template', 'haneri_cart_offer'),
                'title' => 'Abandoned Cart Coupon (2nd)',
                'trigger' => 'Cart left inactive for 24 hours (includes one-time coupon)',
                'audience' => 'Customer',
                'category' => 'UTILITY',
            ],
            [
                'key' => 'admin_order_paid',
                'name' => (string) config('services.whatsapp.admin_order_template', 'haneri_admin_order_paid'),
                'title' => 'Admin New Order Alert',
                'trigger' => 'Paid order received — sent to Order Alert mobiles in Settings',
                'audience' => 'Admin',
                'category' => 'UTILITY',
            ],
        ];

        $metaStatuses = $this->fetchMetaTemplateStatuses();

        $results = [];
        foreach ($definitions as $def) {
            $stats = [
                'sent' => 0,
                'failed' => 0,
                'skipped' => 0,
                'last_triggered_at' => null,
                'last_status' => null,
                'last_recipient' => null,
                'last_error' => null,
            ];

            try {
                $base = WhatsAppLog::query()->where('template', $def['name']);
                $stats['sent'] = (clone $base)->where('status', 'sent')->count();
                $stats['failed'] = (clone $base)->where('status', 'failed')->count();
                $stats['skipped'] = (clone $base)->where('status', 'skipped')->count();
                $latest = (clone $base)->orderByDesc('id')->first();
                if ($latest) {
                    $stats['last_triggered_at'] = optional($latest->sent_at ?? $latest->created_at)->toIso8601String();
                    $stats['last_status'] = $latest->status;
                    $stats['last_recipient'] = $latest->recipient_mobile;
                    $stats['last_error'] = $latest->error_message;
                }
            } catch (\Throwable $e) {
                // Table may not be migrated yet; return zero stats gracefully.
            }

            $results[] = array_merge($def, [
                'meta_status' => $metaStatuses[$def['name']] ?? null,
                'stats' => $stats,
            ]);
        }

        return $results;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function emailTemplates(): array
    {
        $definitions = [
            [
                'key' => 'order_placed',
                'mailable' => OrderPlacedMail::class,
                'name' => 'OrderPlacedMail',
                'title' => 'Order Confirmation',
                'trigger' => 'Order payment is verified via Razorpay checkout or webhook',
                'audience' => 'Customer',
            ],
            [
                'key' => 'shipment_milestone',
                'mailable' => ShipmentMilestoneMail::class,
                'name' => 'ShipmentMilestoneMail',
                'title' => 'Shipment Tracking Update',
                'trigger' => 'Delhivery / Shiprocket AWB milestone (Dispatched, OFD, Delivered, Undelivered, RTO)',
                'audience' => 'Customer',
            ],
            [
                'key' => 'order_status_update',
                'mailable' => OrderStatusUpdate::class,
                'name' => 'OrderStatusUpdate',
                'title' => 'Order Status Update',
                'trigger' => 'Admin manually changes an order status',
                'audience' => 'Customer',
            ],
            [
                'key' => 'abandoned_cart',
                'mailable' => AbandonedCartMail::class,
                'name' => 'AbandonedCartMail',
                'title' => 'Abandoned Cart Reminder',
                'trigger' => 'Cart inactive for 1 hour (1st) and 24 hours with coupon (2nd)',
                'audience' => 'Customer',
            ],
            [
                'key' => 'welcome_user',
                'mailable' => WelcomeUserMail::class,
                'name' => 'WelcomeUserMail',
                'title' => 'Welcome Email',
                'trigger' => 'New customer account is created',
                'audience' => 'Customer',
            ],
            [
                'key' => 'password_reset',
                'mailable' => PasswordResetMail::class,
                'name' => 'PasswordResetMail',
                'title' => 'Password Reset',
                'trigger' => 'Customer requests a password reset link',
                'audience' => 'Customer',
            ],
            [
                'key' => 'quotation',
                'mailable' => QuotationMail::class,
                'name' => 'QuotationMail',
                'title' => 'Quotation Email',
                'trigger' => 'Quotation PDF is generated and emailed to customer',
                'audience' => 'Customer',
            ],
            [
                'key' => 'new_website_order',
                'mailable' => NewWebsiteOrderMail::class,
                'name' => 'NewWebsiteOrderMail',
                'title' => 'Admin New Order Alert',
                'trigger' => 'Paid website order — sent to ORDER_NOTIFICATION_EMAILS',
                'audience' => 'Admin',
            ],
            [
                'key' => 'user_registered',
                'mailable' => UserRegisteredMail::class,
                'name' => 'UserRegisteredMail',
                'title' => 'Admin New User Alert',
                'trigger' => 'New customer registers on the storefront',
                'audience' => 'Admin',
            ],
            [
                'key' => 'contact_form',
                'mailable' => ContactFormSubmittedMail::class,
                'name' => 'ContactFormSubmittedMail',
                'title' => 'Contact Form Submission',
                'trigger' => 'Visitor submits the website contact form',
                'audience' => 'Admin',
            ],
        ];

        $results = [];
        foreach ($definitions as $def) {
            $stats = [
                'sent' => 0,
                'failed' => 0,
                'last_triggered_at' => null,
                'last_status' => null,
                'last_recipient' => null,
                'last_error' => null,
            ];

            try {
                $base = EmailLog::query()->where('mailable_class', $def['mailable']);
                $stats['sent'] = (clone $base)->where('status', 'sent')->count();
                $stats['failed'] = (clone $base)->where('status', 'failed')->count();
                $latest = (clone $base)->orderByDesc('id')->first();
                if ($latest) {
                    $stats['last_triggered_at'] = optional($latest->sent_at ?? $latest->created_at)->toIso8601String();
                    $stats['last_status'] = $latest->status;
                    $stats['last_recipient'] = $latest->recipient_email;
                    $stats['last_error'] = $latest->error_message;
                }
            } catch (\Throwable $e) {
                // Ignore if email_logs is unavailable.
            }

            $results[] = array_merge($def, ['stats' => $stats]);
        }

        return $results;
    }

    /**
     * @return array<string, string>
     */
    private function fetchMetaTemplateStatuses(): array
    {
        $token = (string) config('services.whatsapp.token');
        $wabaId = (string) config('services.whatsapp.business_account_id');
        $version = (string) config('services.whatsapp.api_version', 'v22.0');

        if ($token === '' || $wabaId === '') {
            return [];
        }

        return Cache::remember("whatsapp.meta_template_statuses.{$wabaId}", 300, function () use ($token, $wabaId, $version) {
            try {
                $response = Http::withToken($token)
                    ->timeout(10)
                    ->get("https://graph.facebook.com/{$version}/{$wabaId}/message_templates", [
                        'fields' => 'name,status',
                        'limit' => 100,
                    ]);

                if (! $response->successful()) {
                    return [];
                }

                $map = [];
                foreach ((array) $response->json('data', []) as $row) {
                    if (is_array($row) && ! empty($row['name']) && ! empty($row['status'])) {
                        $map[(string) $row['name']] = strtoupper((string) $row['status']);
                    }
                }

                return $map;
            } catch (\Throwable $e) {
                return [];
            }
        });
    }
}
