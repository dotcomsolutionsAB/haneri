<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class SyncShipmentWhatsAppTemplates extends Command
{
    protected $signature = 'whatsapp:sync-shipment-templates {--dry-run : Print payloads without calling Meta API}';

    protected $description = 'Create the UTILITY WhatsApp templates for shipment AWB status updates in Meta WABA';

    public function handle(): int
    {
        $token = (string) config('services.whatsapp.token');
        $wabaId = (string) config('services.whatsapp.business_account_id');
        $version = (string) config('services.whatsapp.api_version', 'v22.0');
        $language = (string) config('services.whatsapp.utility_language', 'en');
        $frontendUrl = rtrim((string) config('app.frontend_url', env('APP_FRONTEND_URL', 'https://haneri.com')), '/');
        if (str_contains($frontendUrl, 'localhost') || str_contains($frontendUrl, '127.0.0.1')) {
            $frontendUrl = 'https://haneri.com';
        }
        $orderAccessUrl = $frontendUrl . '/orders/access?token={{1}}';
        $orderAccessExample = ['a1b2c3d4e5f6g7h8i9j0k1l2m3n4o5p6q7r8s9t0'];
        $orderTrackUrl = $frontendUrl . '/track/{{1}}';
        $orderTrackExample = ['36348510000475'];

        $templates = [
            [
                'name' => (string) config('services.whatsapp.order_confirmed_template', 'haneri_order_confirmed_v2'),
                'category' => 'UTILITY',
                'language' => $language,
                'components' => [
                    [
                        'type' => 'BODY',
                        'text' => 'Hi {{1}}, your Haneri order #{{2}} for {{3}} (Total: {{4}}) is confirmed. Thank you for shopping with Haneri. We will notify you once your order is ready for dispatch.',
                        'example' => ['body_text' => [['Arnav', '1042', 'Haneri Aura BLDC Ceiling Fan (Matte White) x 1', '₹16,990.00']]],
                    ],
                    [
                        'type' => 'BUTTONS',
                        'buttons' => [[
                            'type' => 'URL',
                            'text' => 'View order',
                            'url' => $orderAccessUrl,
                            'example' => $orderAccessExample,
                        ]],
                    ],
                ],
            ],
            [
                'name' => (string) config('services.whatsapp.order_dispatched_template', 'haneri_order_dispatched_v4'),
                'category' => 'UTILITY',
                'language' => $language,
                'components' => [
                    [
                        'type' => 'BODY',
                        'text' => 'Hi {{1}}, your Haneri order #{{2}} for {{3}} has been dispatched via {{4}}. Tracking AWB: {{5}}. Track your shipment using the link below.',
                        'example' => ['body_text' => [['Arnav', '1042', 'Haneri Aura BLDC Ceiling Fan (Matte White) x 1', 'Delhivery', '36348510000475']]],
                    ],
                    [
                        'type' => 'BUTTONS',
                        'buttons' => [[
                            'type' => 'URL',
                            'text' => 'Track order',
                            'url' => $orderTrackUrl,
                            'example' => $orderTrackExample,
                        ]],
                    ],
                ],
            ],
            [
                'name' => (string) config('services.whatsapp.order_ofd_template', 'haneri_order_out_for_delivery_v4'),
                'category' => 'UTILITY',
                'language' => $language,
                'components' => [
                    [
                        'type' => 'BODY',
                        'text' => 'Hi {{1}}, your Haneri order #{{2}} for {{3}} is out for delivery today with {{4}} (AWB: {{5}}). Please keep your phone reachable for the courier.',
                        'example' => ['body_text' => [['Arnav', '1042', 'Haneri Aura BLDC Ceiling Fan (Matte White) x 1', 'Delhivery', '36348510000475']]],
                    ],
                    [
                        'type' => 'BUTTONS',
                        'buttons' => [[
                            'type' => 'URL',
                            'text' => 'Track order',
                            'url' => $orderTrackUrl,
                            'example' => $orderTrackExample,
                        ]],
                    ],
                ],
            ],
            [
                'name' => (string) config('services.whatsapp.order_delivered_template', 'haneri_order_delivered'),
                'category' => 'UTILITY',
                'language' => $language,
                'components' => [
                    [
                        'type' => 'BODY',
                        'text' => 'Hi {{1}}, your Haneri order #{{2}} for {{3}} has been delivered by {{4}} (AWB: {{5}}). Thank you for shopping with Haneri.',
                        'example' => ['body_text' => [['Arnav', '1042', 'Haneri Aura BLDC Ceiling Fan (Matte White) x 1', 'Delhivery', '36348510000475']]],
                    ],
                    [
                        'type' => 'BUTTONS',
                        'buttons' => [[
                            'type' => 'URL',
                            'text' => 'View order',
                            'url' => $orderAccessUrl,
                            'example' => $orderAccessExample,
                        ]],
                    ],
                ],
            ],
            [
                'name' => (string) config('services.whatsapp.order_undelivered_template', 'haneri_order_undelivered_v4'),
                'category' => 'UTILITY',
                'language' => $language,
                'components' => [
                    [
                        'type' => 'BODY',
                        'text' => 'Hi {{1}}, a delivery attempt for your Haneri order #{{2}} ({{3}}) was unsuccessful ({{4}}). Tracking AWB: {{5}}. The courier will attempt delivery again.',
                        'example' => ['body_text' => [['Arnav', '1042', 'Haneri Aura BLDC Ceiling Fan (Matte White) x 1', 'Consignee unavailable', '36348510000475']]],
                    ],
                    [
                        'type' => 'BUTTONS',
                        'buttons' => [[
                            'type' => 'URL',
                            'text' => 'Track order',
                            'url' => $orderTrackUrl,
                            'example' => $orderTrackExample,
                        ]],
                    ],
                ],
            ],
            [
                'name' => (string) config('services.whatsapp.order_returned_template', 'haneri_order_returned'),
                'category' => 'UTILITY',
                'language' => $language,
                'components' => [
                    [
                        'type' => 'BODY',
                        'text' => 'Hi {{1}}, your Haneri order #{{2}} for {{3}} is being returned to origin by {{4}} (AWB: {{5}}). Please contact Haneri support if you still need it delivered.',
                        'example' => ['body_text' => [['Arnav', '1042', 'Haneri Aura BLDC Ceiling Fan (Matte White) x 1', 'Delhivery', '36348510000475']]],
                    ],
                    [
                        'type' => 'BUTTONS',
                        'buttons' => [[
                            'type' => 'URL',
                            'text' => 'View order',
                            'url' => $orderAccessUrl,
                            'example' => $orderAccessExample,
                        ]],
                    ],
                ],
            ],
            [
                'name' => (string) config('services.whatsapp.order_cancelled_template', 'haneri_order_cancelled'),
                'category' => 'UTILITY',
                'language' => $language,
                'components' => [
                    [
                        'type' => 'BODY',
                        'text' => 'Hi {{1}}, your Haneri order #{{2}} for {{3}} has been cancelled. {{4}} Please reach out to Haneri support if you need any help.',
                        'example' => ['body_text' => [['Arnav', '1042', 'Haneri Aura BLDC Ceiling Fan (Matte White) x 1', 'If you paid online, any eligible refund will be processed shortly.']]],
                    ],
                    [
                        'type' => 'BUTTONS',
                        'buttons' => [[
                            'type' => 'URL',
                            'text' => 'View order',
                            'url' => $orderAccessUrl,
                            'example' => $orderAccessExample,
                        ]],
                    ],
                ],
            ],
            [
                'name' => (string) config('services.whatsapp.order_refunded_template', 'haneri_order_refunded'),
                'category' => 'UTILITY',
                'language' => $language,
                'components' => [
                    [
                        'type' => 'BODY',
                        'text' => 'Hi {{1}}, a refund of Rs. {{2}} for your Haneri order #{{3}} ({{4}}) has been initiated. Please allow 5-7 business days for it to reflect in your original payment method.',
                        'example' => ['body_text' => [['Arnav', '16,990', '1042', 'Haneri Aura BLDC Ceiling Fan (Matte White) x 1']]],
                    ],
                    [
                        'type' => 'BUTTONS',
                        'buttons' => [[
                            'type' => 'URL',
                            'text' => 'View order',
                            'url' => $orderAccessUrl,
                            'example' => $orderAccessExample,
                        ]],
                    ],
                ],
            ],
            [
                'name' => (string) config('services.whatsapp.payment_failed_template', 'haneri_payment_failed'),
                'category' => 'UTILITY',
                'language' => $language,
                'components' => [
                    [
                        'type' => 'BODY',
                        'text' => 'Hi {{1}}, your payment of Rs. {{2}} for Haneri order #{{3}} could not be completed. You can retry payment anytime from your Haneri account.',
                        'example' => ['body_text' => [['Arnav', '16,990', '1042']]],
                    ],
                    [
                        'type' => 'BUTTONS',
                        'buttons' => [[
                            'type' => 'URL',
                            'text' => 'View order',
                            'url' => $orderAccessUrl,
                            'example' => $orderAccessExample,
                        ]],
                    ],
                ],
            ],
            [
                'name' => (string) config('services.whatsapp.order_ready_template', 'haneri_order_ready_for_dispatch'),
                'category' => 'UTILITY',
                'language' => $language,
                'components' => [
                    [
                        'type' => 'BODY',
                        'text' => 'Hi {{1}}, your Haneri order #{{2}} for {{3}} is ready and awaiting collection by {{4}}. AWB: {{5}}. Tracking updates will become available once the courier processes your shipment.',
                        'example' => ['body_text' => [['Arnav', '1042', 'Haneri Aura BLDC Ceiling Fan (Matte White) x 1', 'Delhivery', '36348510000475']]],
                    ],
                    [
                        'type' => 'BUTTONS',
                        'buttons' => [[
                            'type' => 'URL',
                            'text' => 'Track your order',
                            'url' => $orderAccessUrl,
                            'example' => $orderAccessExample,
                        ]],
                    ],
                ],
            ],
            [
                'name' => (string) config('services.whatsapp.refund_processed_template', 'haneri_refund_processed'),
                'category' => 'UTILITY',
                'language' => $language,
                'components' => [
                    [
                        'type' => 'BODY',
                        'text' => 'Hi {{1}}, your refund of Rs. {{2}} for Haneri order #{{3}} ({{4}}) has been processed. Refund reference: {{5}}. The amount will reflect in your account as per your payment provider\'s processing timeline.',
                        'example' => ['body_text' => [['Arnav', '16,990', '1042', 'Haneri Aura BLDC Ceiling Fan (Matte White) x 1', 'rfnd_ABC123']]],
                    ],
                    [
                        'type' => 'BUTTONS',
                        'buttons' => [[
                            'type' => 'URL',
                            'text' => 'View order',
                            'url' => $orderAccessUrl,
                            'example' => $orderAccessExample,
                        ]],
                    ],
                ],
            ],
            [
                'name' => (string) config('services.whatsapp.cart_assistance_template', 'haneri_cart_assistance'),
                'category' => 'UTILITY',
                'language' => $language,
                'components' => [
                    [
                        'type' => 'BODY',
                        'text' => 'Hi {{1}}, still considering {{2}}? If you have questions about product features or choosing the right fan, our team is here to help. Resume your purchase whenever you are ready.',
                        'example' => ['body_text' => [['Arnav', 'Haneri Aura BLDC Ceiling Fan (Matte White)']]],
                    ],
                    [
                        'type' => 'BUTTONS',
                        'buttons' => [[
                            'type' => 'URL',
                            'text' => 'Resume purchase',
                            'url' => $frontendUrl . '/cart?restore={{1}}',
                            'example' => ['abc123restoretoken'],
                        ]],
                    ],
                ],
            ],
            [
                'name' => (string) config('services.whatsapp.installation_support_template', 'haneri_installation_support'),
                'category' => 'UTILITY',
                'language' => $language,
                'components' => [
                    [
                        'type' => 'BODY',
                        'text' => 'Hi {{1}}, we hope you have received your new Haneri fan! For order #{{2}} ({{3}}), for assistance with installation, product setup or any other queries, please connect with our customer support team. We are happy to help!',
                        'example' => ['body_text' => [['Arnav', '1042', 'Haneri Aura BLDC Ceiling Fan (Matte White) x 1']]],
                    ],
                    [
                        'type' => 'BUTTONS',
                        'buttons' => [[
                            'type' => 'URL',
                            'text' => 'Contact support',
                            'url' => $frontendUrl . '/contact',
                        ]],
                    ],
                ],
            ],
        ];

        if ($this->option('dry-run')) {
            foreach ($templates as $tpl) {
                $this->line(json_encode($tpl, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            }
            return self::SUCCESS;
        }

        if ($token === '' || $wabaId === '') {
            $this->error('WHATSAPP_ACCESS_TOKEN and WHATSAPP_BUSINESS_ACCOUNT_ID must be configured.');
            return self::FAILURE;
        }

        $url = "https://graph.facebook.com/{$version}/{$wabaId}/message_templates";

        foreach ($templates as $tpl) {
            $response = Http::withToken($token)->timeout(15)->post($url, $tpl);
            if ($response->successful()) {
                $this->info("Created {$tpl['name']} (status: " . ($response->json('status') ?? 'PENDING') . ')');
            } else {
                $msg = (string) ($response->json('error.error_user_msg') ?: $response->json('error.message') ?: $response->body());
                $this->warn("{$tpl['name']}: {$msg}");
            }
        }

        return self::SUCCESS;
    }
}
