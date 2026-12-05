<?php

namespace App\Http\Controllers;

use App\Mail\AbandonedCartMail;
use App\Mail\ContactFormSubmittedMail;
use App\Mail\DeliveryFailedMail;
use App\Mail\InstallationSupportMail;
use App\Mail\ReadyForDispatchMail;
use App\Mail\NewWebsiteOrderMail;
use App\Mail\OrderPlacedMail;
use App\Mail\OrderStatusUpdate;
use App\Mail\PasswordResetMail;
use App\Mail\QuotationMail;
use App\Mail\ShipmentMilestoneMail;
use App\Mail\UserRegisteredMail;
use App\Mail\WelcomeUserMail;
use App\Models\ContactFormModel;
use App\Models\EmailLog;
use App\Models\OrderModel;
use App\Models\OrderShipment;
use App\Models\QuotationModel;
use App\Models\User;
use App\Models\WhatsAppLog;
use Carbon\Carbon;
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

    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'channel' => 'required|in:email,whatsapp',
            'key' => 'required|string|max:80',
            'milestone' => 'nullable|in:dispatched,out_for_delivery,delivered,undelivered,returned',
        ]);

        if ($data['channel'] === 'whatsapp') {
            return $this->previewWhatsApp($data['key']);
        }

        return $this->previewEmail($data['key'], $data['milestone'] ?? 'dispatched');
    }

    private function previewEmail(string $key, string $milestone): JsonResponse
    {
        $user = new User([
            'name' => 'Arnav Kapur',
            'email' => 'arnav@example.com',
            'mobile' => '9876543210',
        ]);
        $user->id = 42;

        $order = new OrderModel([
            'user_id' => 42,
            'total_amount' => 16990,
            'status' => 'processing',
            'payment_status' => 'paid',
            'shipping_address' => 'A-48, Sector 57, Noida, Uttar Pradesh - 201301',
        ]);
        $order->id = 1042;
        $order->created_at = now();

        $items = [
            [
                'product_name' => 'Haneri Aura BLDC Ceiling Fan',
                'variant_value' => 'Matte White · 1200mm',
                'quantity' => 1,
                'price' => 16990,
                'unit_price' => 16990,
                'subtotal' => 16990,
                'total' => 16990,
                'name' => 'Haneri Aura BLDC Ceiling Fan',
                'variant' => 'Matte White · 1200mm',
                'qty' => 1,
                'image' => '',
            ],
        ];

        $shipment = new OrderShipment([
            'order_id' => 1042,
            'courier' => 'Delhivery',
            'awb_no' => '36348510000475',
            'status' => 'in_transit',
        ]);
        $shipment->id = 88;

        $contact = new ContactFormModel([
            'name' => 'Priya Sharma',
            'email' => 'priya@example.com',
            'phone' => '9876543210',
            'subject' => 'Bulk order enquiry',
            'message' => 'Hello, I would like a quote for 12 BLDC ceiling fans for our new office in Noida.',
        ]);
        $contact->id = 19;
        $contact->created_at = now();

        $quotation = new QuotationModel([
            'user_id' => 42,
            'total_amount' => 145000,
            'status' => 'sent',
        ]);
        $quotation->id = 12;
        $quotation->created_at = now();

        $statusLabels = [
            'dispatched' => 'In Transit',
            'out_for_delivery' => 'Out for Delivery',
            'delivered' => 'Delivered',
            'undelivered' => 'Consignee Unavailable',
            'returned' => 'Returned to Origin (RTO)',
        ];

        try {
            $mailable = match ($key) {
                'order_placed' => new OrderPlacedMail($user, $order, $items),
                'shipment_milestone' => new ShipmentMilestoneMail(
                    $user,
                    $order,
                    $shipment,
                    $milestone,
                    $statusLabels[$milestone] ?? 'In Transit',
                    'Noida Hub',
                    now()->format('d M Y, h:i A'),
                    [['awb' => '36348510000475', 'url' => 'https://www.delhivery.com/track-v2/package/36348510000475']]
                ),
                'order_status_update' => new OrderStatusUpdate($order, $user, 'dispatched', 'paid'),
                'order_cancelled' => new \App\Mail\OrderCancelledMail($order, $user),
                'order_refunded' => new \App\Mail\OrderRefundedMail($order, $user),
                'payment_failed' => new \App\Mail\PaymentFailedMail($order, $user),
                'abandoned_cart' => new AbandonedCartMail(
                    $user,
                    $items,
                    3,
                    'HANERI10',
                    10,
                    Carbon::now()->addHours(4),
                    'https://haneri.com/cart'
                ),
                'ready_for_dispatch' => new \App\Mail\ReadyForDispatchMail(
                    $user,
                    $order,
                    'Delhivery',
                    [['awb' => '36348510000475', 'url' => 'https://www.delhivery.com/track-v2/package/36348510000475']]
                ),
                'delivery_failed' => new \App\Mail\DeliveryFailedMail($user, $order, 'Delhivery', 'Consignee unavailable'),
                'installation_support' => new \App\Mail\InstallationSupportMail($user, $order, 'Haneri Aura BLDC Ceiling Fan'),
                'welcome_user' => new WelcomeUserMail($user, (string) config('app.name', 'Haneri')),
                'password_reset' => new PasswordResetMail($user, 'Haneri@2026'),
                'quotation' => new QuotationMail($quotation, $user),
                'new_website_order' => new NewWebsiteOrderMail($user, $order, $items),
                'user_registered' => new UserRegisteredMail($user, 'Haneri@2026'),
                'contact_form' => new ContactFormSubmittedMail($contact),
                default => null,
            };

            if (! $mailable) {
                return response()->json(['success' => false, 'message' => 'Unknown email template.'], 404);
            }

            $subject = method_exists($mailable, 'subjectLine')
                ? $mailable->subjectLine()
                : (method_exists($mailable, 'envelope') ? ($mailable->envelope()->subject ?? $key) : $key);

            $html = $mailable->render();

            return response()->json([
                'success' => true,
                'data' => [
                    'channel' => 'email',
                    'key' => $key,
                    'subject' => $subject,
                    'html' => $html,
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Unable to render email preview: ' . $e->getMessage(),
            ], 500);
        }
    }

    private function previewWhatsApp(string $key): JsonResponse
    {
        $fallbacks = [
            'otp' => [
                'name' => (string) config('services.whatsapp.otp_template', 'haneri_otp'),
                'category' => 'AUTHENTICATION',
                'body' => '{{1}} is your verification code. For your security, do not share this code.',
                'buttons' => [['type' => 'COPY_CODE', 'text' => 'Copy code']],
            ],
            'order_confirmed' => [
                'name' => (string) config('services.whatsapp.order_confirmed_template', 'haneri_order_confirmed_v2'),
                'category' => 'UTILITY',
                'body' => 'Hi {{1}}, your Haneri order #{{2}} for {{3}} (Total: {{4}}) is confirmed. Thank you for shopping with Haneri. We will notify you once your order is ready for dispatch.',
                'buttons' => [['type' => 'URL', 'text' => 'View order', 'url' => 'https://haneri.com/orders/access?token={{1}}']],
            ],
            'order_dispatched' => [
                'name' => (string) config('services.whatsapp.order_dispatched_template', 'haneri_order_dispatched_v4'),
                'category' => 'UTILITY',
                'body' => 'Hi {{1}}, your Haneri order #{{2}} for {{3}} has been dispatched via {{4}}. Tracking AWB: {{5}}. Track your shipment using the link below.',
                'buttons' => [['type' => 'URL', 'text' => 'Track order', 'url' => 'https://haneri.com/track/{{1}}']],
            ],
            'order_out_for_delivery' => [
                'name' => (string) config('services.whatsapp.order_ofd_template', 'haneri_order_out_for_delivery_v4'),
                'category' => 'UTILITY',
                'body' => 'Hi {{1}}, your Haneri order #{{2}} for {{3}} is out for delivery today with {{4}} (AWB: {{5}}). Please keep your phone reachable for the courier.',
                'buttons' => [['type' => 'URL', 'text' => 'Track order', 'url' => 'https://haneri.com/track/{{1}}']],
            ],
            'order_delivered' => [
                'name' => (string) config('services.whatsapp.order_delivered_template', 'haneri_order_delivered_v3'),
                'category' => 'UTILITY',
                'body' => 'Hi {{1}}, your Haneri order #{{2}} for {{3}} has been delivered by {{4}} (AWB: {{5}}). Thank you for shopping with Haneri.',
                'buttons' => [['type' => 'URL', 'text' => 'View order', 'url' => 'https://haneri.com/orders/access?token={{1}}']],
            ],
            'order_undelivered' => [
                'name' => (string) config('services.whatsapp.order_undelivered_template', 'haneri_order_undelivered_v4'),
                'category' => 'UTILITY',
                'body' => 'Hi {{1}}, a delivery attempt for your Haneri order #{{2}} ({{3}}) was unsuccessful ({{4}}). Tracking AWB: {{5}}. The courier will attempt delivery again.',
                'buttons' => [['type' => 'URL', 'text' => 'Track order', 'url' => 'https://haneri.com/track/{{1}}']],
            ],
            'order_returned' => [
                'name' => (string) config('services.whatsapp.order_returned_template', 'haneri_order_returned_v3'),
                'category' => 'UTILITY',
                'body' => 'Hi {{1}}, your Haneri order #{{2}} for {{3}} is being returned to origin by {{4}} (AWB: {{5}}). Please contact Haneri support if you still need it delivered.',
                'buttons' => [['type' => 'URL', 'text' => 'View order', 'url' => 'https://haneri.com/orders/access?token={{1}}']],
            ],
            'order_cancelled' => [
                'name' => (string) config('services.whatsapp.order_cancelled_template', 'haneri_order_cancelled_v3'),
                'category' => 'UTILITY',
                'body' => 'Hi {{1}}, your Haneri order #{{2}} for {{3}} has been cancelled. {{4}} Please reach out to Haneri support if you need any help.',
                'buttons' => [['type' => 'URL', 'text' => 'View order', 'url' => 'https://haneri.com/orders/access?token={{1}}']],
            ],
            'order_refunded' => [
                'name' => (string) config('services.whatsapp.order_refunded_template', 'haneri_order_refunded_v3'),
                'category' => 'UTILITY',
                'body' => 'Hi {{1}}, a refund of Rs. {{2}} for your Haneri order #{{3}} ({{4}}) has been initiated. Please allow 5-7 business days for it to reflect in your original payment method.',
                'buttons' => [['type' => 'URL', 'text' => 'View order', 'url' => 'https://haneri.com/orders/access?token={{1}}']],
            ],
            'payment_failed' => [
                'name' => (string) config('services.whatsapp.payment_failed_template', 'haneri_payment_failed_v2'),
                'category' => 'UTILITY',
                'body' => 'Hi {{1}}, your payment of Rs. {{2}} for Haneri order #{{3}} could not be completed. You can retry payment anytime from your Haneri account.',
                'buttons' => [['type' => 'URL', 'text' => 'View order', 'url' => 'https://haneri.com/orders/access?token={{1}}']],
            ],
            'checkout_incomplete' => [
                'name' => (string) config('services.whatsapp.checkout_incomplete_template', 'haneri_checkout_incomplete'),
                'category' => 'UTILITY',
                'body' => 'Hi {{1}}, you left {{2}} in your Haneri cart. Complete your checkout whenever you are ready.',
                'buttons' => [['type' => 'URL', 'text' => 'Resume checkout', 'url' => 'https://haneri.com/cart?restore={{1}}']],
            ],
            'cart_coupon' => [
                'name' => (string) config('services.whatsapp.cart_coupon_template', 'haneri_cart_offer'),
                'category' => 'UTILITY',
                'body' => 'Hi {{1}}, your cart ({{2}}) is still waiting. Use code {{3}} for {{4}} off (valid until {{5}}).',
                'buttons' => [['type' => 'URL', 'text' => 'Complete order', 'url' => 'https://haneri.com/cart?restore={{1}}']],
            ],
            'order_ready_for_dispatch' => [
                'name' => (string) config('services.whatsapp.order_ready_template', 'haneri_order_ready_for_dispatch_v2'),
                'category' => 'UTILITY',
                'body' => 'Hi {{1}}, your Haneri order #{{2}} for {{3}} is ready and awaiting collection by {{4}}. AWB: {{5}}. Tracking updates will become available once the courier processes your shipment.',
                'buttons' => [['type' => 'URL', 'text' => 'Track your order', 'url' => 'https://haneri.com/orders/access?token={{1}}']],
            ],
            'refund_processed' => [
                'name' => (string) config('services.whatsapp.refund_processed_template', 'haneri_refund_processed_v2'),
                'category' => 'UTILITY',
                'body' => 'Hi {{1}}, your refund of Rs. {{2}} for Haneri order #{{3}} ({{4}}) has been processed. Refund reference: {{5}}. The amount will reflect in your account as per your payment provider\'s processing timeline.',
                'buttons' => [['type' => 'URL', 'text' => 'View order', 'url' => 'https://haneri.com/orders/access?token={{1}}']],
            ],
            'cart_assistance' => [
                'name' => (string) config('services.whatsapp.cart_assistance_template', 'haneri_cart_assistance'),
                'category' => 'UTILITY',
                'body' => 'Hi {{1}}, still considering {{2}}? If you have questions about product features or choosing the right fan, our team is here to help. Resume your purchase whenever you are ready.',
                'buttons' => [['type' => 'URL', 'text' => 'Resume purchase', 'url' => 'https://haneri.com/cart?restore={{1}}']],
            ],
            'installation_support' => [
                'name' => (string) config('services.whatsapp.installation_support_template', 'haneri_installation_support'),
                'category' => 'UTILITY',
                'body' => 'Hi {{1}}, we hope you have received your new Haneri fan! For order #{{2}} ({{3}}), for assistance with installation, product setup or any other queries, please connect with our customer support team. We are happy to help!',
                'buttons' => [['type' => 'URL', 'text' => 'Contact support', 'url' => 'https://haneri.com/contact']],
            ],
            'admin_order_paid' => [
                'name' => (string) config('services.whatsapp.admin_order_template', 'haneri_admin_order_paid'),
                'category' => 'UTILITY',
                'body' => 'New paid order #{{1}} from {{2}} ({{3}}): {{4}} — Total {{5}}.',
                'buttons' => [['type' => 'URL', 'text' => 'Open order', 'url' => 'https://haneri.com/admin/orders/{{1}}']],
            ],
        ];

        if (! isset($fallbacks[$key])) {
            return response()->json(['success' => false, 'message' => 'Unknown WhatsApp template.'], 404);
        }

        $tpl = $fallbacks[$key];
        $metaTemplates = $this->fetchMetaTemplatesFull();
        $meta = $metaTemplates[$tpl['name']] ?? null;

        $header = null;
        $body = $tpl['body'];
        $footer = null;
        $buttons = $tpl['buttons'];
        $status = $meta['status'] ?? null;
        $category = $meta['category'] ?? $tpl['category'];

        if (is_array($meta['components'] ?? null)) {
            $buttons = [];
            foreach ($meta['components'] as $comp) {
                $type = strtoupper((string) ($comp['type'] ?? ''));
                if ($type === 'HEADER' && ! empty($comp['text'])) {
                    $header = (string) $comp['text'];
                } elseif ($type === 'BODY' && ! empty($comp['text'])) {
                    $body = (string) $comp['text'];
                } elseif ($type === 'FOOTER' && ! empty($comp['text'])) {
                    $footer = (string) $comp['text'];
                } elseif ($type === 'BUTTONS' && is_array($comp['buttons'] ?? null)) {
                    $buttons = $comp['buttons'];
                }
            }
        }

        return response()->json([
            'success' => true,
            'data' => [
                'channel' => 'whatsapp',
                'key' => $key,
                'template_name' => $tpl['name'],
                'category' => $category,
                'status' => $status,
                'header' => $header,
                'body' => $body,
                'footer' => $footer,
                'buttons' => $buttons,
            ],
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
                'name' => (string) config('services.whatsapp.order_confirmed_template', 'haneri_order_confirmed_v2'),
                'title' => 'Order Confirmed',
                'trigger' => 'Order payment is verified via Razorpay checkout or webhook',
                'audience' => 'Customer',
                'category' => 'UTILITY',
            ],
            [
                'key' => 'order_dispatched',
                'name' => (string) config('services.whatsapp.order_dispatched_template', 'haneri_order_dispatched_v4'),
                'title' => 'Order Dispatched',
                'trigger' => 'AWB status updates to Picked Up / In Transit / Shipped',
                'audience' => 'Customer',
                'category' => 'UTILITY',
            ],
            [
                'key' => 'order_out_for_delivery',
                'name' => (string) config('services.whatsapp.order_ofd_template', 'haneri_order_out_for_delivery_v4'),
                'title' => 'Out for Delivery',
                'trigger' => 'AWB status updates to Out for Delivery (OFD)',
                'audience' => 'Customer',
                'category' => 'UTILITY',
            ],
            [
                'key' => 'order_delivered',
                'name' => (string) config('services.whatsapp.order_delivered_template', 'haneri_order_delivered_v3'),
                'title' => 'Order Delivered',
                'trigger' => 'AWB status updates to Delivered',
                'audience' => 'Customer',
                'category' => 'UTILITY',
            ],
            [
                'key' => 'order_undelivered',
                'name' => (string) config('services.whatsapp.order_undelivered_template', 'haneri_order_undelivered_v4'),
                'title' => 'Delivery Attempt Failed',
                'trigger' => 'AWB status updates to Undelivered / Consignee Unavailable',
                'audience' => 'Customer',
                'category' => 'UTILITY',
            ],
            [
                'key' => 'order_returned',
                'name' => (string) config('services.whatsapp.order_returned_template', 'haneri_order_returned_v3'),
                'title' => 'Order Returned to Origin',
                'trigger' => 'AWB status updates to RTO / Returned to Seller',
                'audience' => 'Customer',
                'category' => 'UTILITY',
            ],
            [
                'key' => 'order_cancelled',
                'name' => (string) config('services.whatsapp.order_cancelled_template', 'haneri_order_cancelled_v3'),
                'title' => 'Order Cancelled',
                'trigger' => 'Order cancelled by customer, admin, or 48h unpaid timeout',
                'audience' => 'Customer',
                'category' => 'UTILITY',
            ],
            [
                'key' => 'order_refunded',
                'name' => (string) config('services.whatsapp.order_refunded_template', 'haneri_order_refunded_v3'),
                'title' => 'Order Refunded',
                'trigger' => 'Order or payment status updated to Refunded',
                'audience' => 'Customer',
                'category' => 'UTILITY',
            ],
            [
                'key' => 'payment_failed',
                'name' => (string) config('services.whatsapp.payment_failed_template', 'haneri_payment_failed_v2'),
                'title' => 'Payment Failed',
                'trigger' => 'Razorpay payment fails (callback, webhook, or admin status)',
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
                'title' => 'Abandoned Cart Offer (3rd)',
                'trigger' => 'Cart left inactive for 48 hours (includes one-time discount code)',
                'audience' => 'Customer',
                'category' => 'UTILITY',
            ],
            [
                'key' => 'cart_assistance',
                'name' => (string) config('services.whatsapp.cart_assistance_template', 'haneri_cart_assistance'),
                'title' => 'Abandoned Cart Assistance (2nd)',
                'trigger' => 'Cart left inactive for 24 hours (no discount)',
                'audience' => 'Customer',
                'category' => 'UTILITY',
            ],
            [
                'key' => 'order_ready_for_dispatch',
                'name' => (string) config('services.whatsapp.order_ready_template', 'haneri_order_ready_for_dispatch_v2'),
                'title' => 'Ready for Dispatch',
                'trigger' => 'AWB generated / shipment manifested, before courier pickup',
                'audience' => 'Customer',
                'category' => 'UTILITY',
            ],
            [
                'key' => 'refund_processed',
                'name' => (string) config('services.whatsapp.refund_processed_template', 'haneri_refund_processed_v2'),
                'title' => 'Refund Processed',
                'trigger' => 'Razorpay refund.processed webhook (refund confirmed)',
                'audience' => 'Customer',
                'category' => 'UTILITY',
            ],
            [
                'key' => 'installation_support',
                'name' => (string) config('services.whatsapp.installation_support_template', 'haneri_installation_support'),
                'title' => 'Installation & Support',
                'trigger' => '5 hours after a shipment is delivered',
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
                'key' => 'order_cancelled',
                'mailable' => \App\Mail\OrderCancelledMail::class,
                'name' => 'OrderCancelledMail',
                'title' => 'Order Cancelled',
                'trigger' => 'Order cancelled by customer, admin, or 48h unpaid timeout',
                'audience' => 'Customer',
            ],
            [
                'key' => 'order_refunded',
                'mailable' => \App\Mail\OrderRefundedMail::class,
                'name' => 'OrderRefundedMail',
                'title' => 'Order Refunded',
                'trigger' => 'Order or payment status updated to Refunded',
                'audience' => 'Customer',
            ],
            [
                'key' => 'payment_failed',
                'mailable' => \App\Mail\PaymentFailedMail::class,
                'name' => 'PaymentFailedMail',
                'title' => 'Payment Failed',
                'trigger' => 'Razorpay payment fails (callback, webhook, or admin status)',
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
                'trigger' => 'Cart inactive for 1 hour (1st), 24 hours purchase assistance (2nd), 48 hours with discount code (3rd)',
                'audience' => 'Customer',
            ],
            [
                'key' => 'ready_for_dispatch',
                'mailable' => ReadyForDispatchMail::class,
                'name' => 'ReadyForDispatchMail',
                'title' => 'Ready for Dispatch',
                'trigger' => 'AWB generated / shipment manifested, before courier pickup',
                'audience' => 'Customer',
            ],
            [
                'key' => 'delivery_failed',
                'mailable' => DeliveryFailedMail::class,
                'name' => 'DeliveryFailedMail',
                'title' => 'Delivery Attempt Failed',
                'trigger' => 'Delhivery NDR / Shiprocket Undelivered',
                'audience' => 'Customer',
            ],
            [
                'key' => 'installation_support',
                'mailable' => InstallationSupportMail::class,
                'name' => 'InstallationSupportMail',
                'title' => 'Installation & Support',
                'trigger' => '5 hours after a shipment is delivered',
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
        $map = [];
        foreach ($this->fetchMetaTemplatesFull() as $name => $row) {
            if (! empty($row['status'])) {
                $map[$name] = strtoupper((string) $row['status']);
            }
        }

        return $map;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function fetchMetaTemplatesFull(): array
    {
        $token = (string) config('services.whatsapp.token');
        $wabaId = (string) config('services.whatsapp.business_account_id');
        $version = (string) config('services.whatsapp.api_version', 'v22.0');

        if ($token === '' || $wabaId === '') {
            return [];
        }

        return Cache::remember("whatsapp.meta_templates_full.{$wabaId}", 300, function () use ($token, $wabaId, $version) {
            try {
                $response = Http::withToken($token)
                    ->timeout(10)
                    ->get("https://graph.facebook.com/{$version}/{$wabaId}/message_templates", [
                        'fields' => 'name,status,category,components',
                        'limit' => 100,
                    ]);

                if (! $response->successful()) {
                    return [];
                }

                $map = [];
                foreach ((array) $response->json('data', []) as $row) {
                    if (is_array($row) && ! empty($row['name'])) {
                        $map[(string) $row['name']] = $row;
                    }
                }

                return $map;
            } catch (\Throwable $e) {
                return [];
            }
        });
    }
}
