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

        $templates = [
            [
                'name' => (string) config('services.whatsapp.order_dispatched_template', 'haneri_order_dispatched'),
                'category' => 'UTILITY',
                'language' => $language,
                'components' => [
                    [
                        'type' => 'BODY',
                        'text' => 'Hi {{1}}, your Haneri order #{{2}} has been dispatched via {{3}}. Tracking AWB: {{4}}.',
                        'example' => ['body_text' => [['Arnav', '1042', 'Delhivery', '36348510000475']]],
                    ],
                    [
                        'type' => 'BUTTONS',
                        'buttons' => [[
                            'type' => 'URL',
                            'text' => 'View order',
                            'url' => $frontendUrl . '/account/orders/{{1}}',
                            'example' => ['1042'],
                        ]],
                    ],
                ],
            ],
            [
                'name' => (string) config('services.whatsapp.order_ofd_template', 'haneri_order_out_for_delivery'),
                'category' => 'UTILITY',
                'language' => $language,
                'components' => [
                    [
                        'type' => 'BODY',
                        'text' => 'Hi {{1}}, your Haneri order #{{2}} is out for delivery today with {{3}} (AWB: {{4}}). Please keep your phone reachable for the courier.',
                        'example' => ['body_text' => [['Arnav', '1042', 'Delhivery', '36348510000475']]],
                    ],
                    [
                        'type' => 'BUTTONS',
                        'buttons' => [[
                            'type' => 'URL',
                            'text' => 'View order',
                            'url' => $frontendUrl . '/account/orders/{{1}}',
                            'example' => ['1042'],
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
                        'text' => 'Hi {{1}}, your Haneri order #{{2}} has been delivered by {{3}} (AWB: {{4}}). Thank you for shopping with Haneri.',
                        'example' => ['body_text' => [['Arnav', '1042', 'Delhivery', '36348510000475']]],
                    ],
                    [
                        'type' => 'BUTTONS',
                        'buttons' => [[
                            'type' => 'URL',
                            'text' => 'View order',
                            'url' => $frontendUrl . '/account/orders/{{1}}',
                            'example' => ['1042'],
                        ]],
                    ],
                ],
            ],
            [
                'name' => (string) config('services.whatsapp.order_undelivered_template', 'haneri_order_undelivered'),
                'category' => 'UTILITY',
                'language' => $language,
                'components' => [
                    [
                        'type' => 'BODY',
                        'text' => 'Hi {{1}}, a delivery attempt for your Haneri order #{{2}} was unsuccessful ({{3}}). Tracking AWB: {{4}}. The courier will attempt delivery again.',
                        'example' => ['body_text' => [['Arnav', '1042', 'Consignee unavailable', '36348510000475']]],
                    ],
                    [
                        'type' => 'BUTTONS',
                        'buttons' => [[
                            'type' => 'URL',
                            'text' => 'View order',
                            'url' => $frontendUrl . '/account/orders/{{1}}',
                            'example' => ['1042'],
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
                        'text' => 'Hi {{1}}, your Haneri order #{{2}} is being returned to origin by {{3}} (AWB: {{4}}). Please contact Haneri support if you still need it delivered.',
                        'example' => ['body_text' => [['Arnav', '1042', 'Delhivery', '36348510000475']]],
                    ],
                    [
                        'type' => 'BUTTONS',
                        'buttons' => [[
                            'type' => 'URL',
                            'text' => 'View order',
                            'url' => $frontendUrl . '/account/orders/{{1}}',
                            'example' => ['1042'],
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
                        'text' => 'Hi {{1}}, your Haneri order #{{2}} has been cancelled. {{3}} Please reach out to Haneri support if you need any help.',
                        'example' => ['body_text' => [['Arnav', '1042', 'If you paid online, any eligible refund will be processed shortly.']]],
                    ],
                    [
                        'type' => 'BUTTONS',
                        'buttons' => [[
                            'type' => 'URL',
                            'text' => 'View order',
                            'url' => $frontendUrl . '/account/orders/{{1}}',
                            'example' => ['1042'],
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
                        'text' => 'Hi {{1}}, a refund of Rs. {{2}} for your Haneri order #{{3}} has been initiated. Please allow 5-7 business days for it to reflect in your original payment method.',
                        'example' => ['body_text' => [['Arnav', '16,990', '1042']]],
                    ],
                    [
                        'type' => 'BUTTONS',
                        'buttons' => [[
                            'type' => 'URL',
                            'text' => 'View order',
                            'url' => $frontendUrl . '/account/orders/{{1}}',
                            'example' => ['1042'],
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
                            'url' => $frontendUrl . '/account/orders/{{1}}',
                            'example' => ['1042'],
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
