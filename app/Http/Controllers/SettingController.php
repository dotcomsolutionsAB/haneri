<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Models\SettingModel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class SettingController extends Controller
{
    public const ANALYTICS_KEY = 'analytics';
    public const ANALYTICS_CACHE_KEY = 'site.analytics';
    public const SELLER_KEY = 'seller';
    public const ABANDONED_CART_KEY = 'abandoned_cart';
    public const ORDER_ALERTS_KEY = 'order_alerts';
    public const SHIPROCKET_KEY = 'shiprocket';
    public const SALES_INVOICE_KEY = 'sales_invoice';
    public const EMAIL_KEY = 'email';
    public const PART_COD_KEY = 'part_cod';
    public const LANDING_HERO_KEY = 'landing_hero';

    /**
     * Fetch all settings (Admin only)
     */
    public function index()
    {
        $user = Auth::user();
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $settings = SettingModel::all();

        return $settings->isNotEmpty()
            ? response()->json(['message' => 'Settings retrieved successfully!', 'data' => $settings->makeHidden(['id', 'created_at', 'updated_at']), 'count' => count($settings)], 200)
            : response()->json(['message' => 'No settings found.'], 400);
    }

    /**
     * Update a specific setting (Admin only)
     */
    public function update(Request $request, $key)
    {
        $user = Auth::user();
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $request->validate([
            'value' => 'required|json',
        ]);

        $setting = SettingModel::where('key', $key)->first();

        if (!$setting) {
            return response()->json(['message' => 'Setting not found.'], 404);
        }

        $setting->update([
            'value' => $request->input('value'),
        ]);

        if ($key === self::ANALYTICS_KEY) {
            Cache::forget(self::ANALYTICS_CACHE_KEY);
        }

        unset($setting['id'], $setting['created_at'], $setting['updated_at']);

        return response()->json(['message' => 'Setting updated successfully!', 'data' => $setting], 200);
    }

    public function showSeller(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Seller details fetched successfully.',
            'data' => self::sellerDetails(),
        ]);
    }

    public function updateSeller(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'address' => 'required|string|max:500',
            'gstin' => ['nullable', 'string', 'max:15', 'regex:/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/i'],
            'state' => 'nullable|string|max:80',
        ]);

        $payload = [
            'name' => self::nullableTrim($data['name']),
            'address' => self::nullableTrim($data['address']),
            'gstin' => strtoupper(self::nullableTrim($data['gstin'] ?? null) ?? ''),
            'state' => self::nullableTrim($data['state'] ?? null) ?? '',
        ];

        if ($payload['name'] === null || $payload['address'] === null) {
            throw ValidationException::withMessages([
                'name' => ['Seller name and address are required.'],
            ]);
        }

        SettingModel::updateOrCreate(
            ['key' => self::SELLER_KEY],
            ['value' => json_encode($payload)]
        );

        return response()->json([
            'success' => true,
            'message' => 'Seller details saved.',
            'data' => $payload,
        ]);
    }

    /**
     * Name and address printed on the Delhivery label (seller_name / seller_add).
     *
     * @return array{name: string, address: string, gstin: string, state: string}
     */
    public static function sellerDetails(): array
    {
        $defaults = [
            'name' => trim((string) config('shipping.seller_name', 'HANERI ELECTRICAL LLP')),
            'address' => trim((string) config('shipping.seller_address', '')),
            'gstin' => strtoupper(trim((string) config('shipping.seller_gstin', ''))),
            'state' => trim((string) config('shipping.seller_state', '')),
        ];

        $row = SettingModel::where('key', self::SELLER_KEY)->first();
        if (!$row || empty($row->value)) {
            return $defaults;
        }

        $decoded = json_decode($row->value, true);
        if (!is_array($decoded)) {
            return $defaults;
        }

        $name = self::nullableTrim($decoded['name'] ?? null);
        $address = self::nullableTrim($decoded['address'] ?? null);
        $gstin = self::nullableTrim($decoded['gstin'] ?? null);
        $state = self::nullableTrim($decoded['state'] ?? null);

        // Prefer saved GSTIN; if the row has an empty string, fall back to config default.
        $resolvedGstin = strtoupper($gstin ?? $defaults['gstin']);
        if ($resolvedGstin === '' && $defaults['gstin'] !== '') {
            $resolvedGstin = $defaults['gstin'];
        }

        return [
            'name' => $name ?? $defaults['name'],
            'address' => $address ?? $defaults['address'],
            'gstin' => $resolvedGstin,
            'state' => $state ?? $defaults['state'],
        ];
    }

    public function showSalesInvoice(): JsonResponse
    {
        $config = self::salesInvoiceConfig();

        return response()->json([
            'success' => true,
            'message' => 'Sales invoice series fetched successfully.',
            'data' => [
                'prefix' => $config['prefix'],
                'next_number' => $config['next_number'],
                'pad' => $config['pad'],
                'preview' => self::formatSalesInvoiceNumber($config),
            ],
        ]);
    }

    public function updateSalesInvoice(Request $request): JsonResponse
    {
        $data = $request->validate([
            'prefix' => ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9][A-Za-z0-9 \-\/]*$/'],
            'next_number' => 'required|integer|min:1|max:9999999',
            'pad' => 'required|integer|min:1|max:8',
        ]);

        $config = [
            'prefix' => trim($data['prefix']),
            'next_number' => (int) $data['next_number'],
            'pad' => (int) $data['pad'],
        ];

        SettingModel::updateOrCreate(
            ['key' => self::SALES_INVOICE_KEY],
            ['value' => json_encode($config)]
        );

        return $this->showSalesInvoice();
    }

    /**
     * Take the next sales invoice number and advance the counter.
     */
    public static function allocateSalesInvoiceNumber(): string
    {
        return DB::transaction(function () {
            $row = SettingModel::where('key', self::SALES_INVOICE_KEY)->lockForUpdate()->first();
            $parsed = json_decode((string) ($row->value ?? ''), true);
            $config = self::salesInvoiceConfig(is_array($parsed) ? $parsed : []);
            $number = self::formatSalesInvoiceNumber($config);
            $config['next_number']++;

            SettingModel::updateOrCreate(
                ['key' => self::SALES_INVOICE_KEY],
                ['value' => json_encode($config)]
            );

            return $number;
        });
    }

    /**
     * @param  array<string, mixed>|null  $decoded
     * @return array{prefix: string, next_number: int, pad: int}
     */
    public static function salesInvoiceConfig(?array $decoded = null): array
    {
        if ($decoded === null) {
            $row = SettingModel::where('key', self::SALES_INVOICE_KEY)->first();
            $stored = $row ? json_decode($row->value ?? '', true) : null;
            $decoded = is_array($stored) ? $stored : [];
        }

        $prefix = trim((string) ($decoded['prefix'] ?? 'HAN-INV-'));
        if ($prefix === '') {
            $prefix = 'HAN-INV-';
        }
        $next = (int) ($decoded['next_number'] ?? 1);
        $pad = (int) ($decoded['pad'] ?? 4);

        return [
            'prefix' => $prefix,
            'next_number' => max(1, $next),
            'pad' => min(8, max(1, $pad)),
        ];
    }

    /**
     * @param  array{prefix: string, next_number: int, pad: int}  $config
     */
    public static function formatSalesInvoiceNumber(array $config): string
    {
        return $config['prefix'].str_pad((string) $config['next_number'], $config['pad'], '0', STR_PAD_LEFT);
    }

    public function showPartCod(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Part COD settings fetched successfully.',
            'data' => self::partCod(),
        ]);
    }

    public function updatePartCod(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => 'required|boolean',
            'advance_percent' => 'required|integer|min:1|max:99',
            'min_order' => 'nullable|numeric|min:0',
            'max_order' => 'nullable|numeric|min:1',
        ]);

        $min = isset($data['min_order']) ? (float) $data['min_order'] : null;
        $max = isset($data['max_order']) ? (float) $data['max_order'] : null;
        if ($min !== null && $max !== null && $max < $min) {
            return response()->json([
                'success' => false,
                'message' => 'The maximum order value must be higher than the minimum.',
            ], 422);
        }

        SettingModel::updateOrCreate(
            ['key' => self::PART_COD_KEY],
            ['value' => json_encode([
                'enabled' => (bool) $data['enabled'],
                'advance_percent' => (int) $data['advance_percent'],
                'min_order' => $min,
                'max_order' => $max,
            ])]
        );

        return response()->json([
            'success' => true,
            'message' => 'Part COD settings saved.',
            'data' => self::partCod(),
        ]);
    }

    /**
     * Off until an admin turns it on.
     *
     * @return array{enabled: bool, advance_percent: int, min_order: ?float, max_order: ?float}
     */
    public static function partCod(): array
    {
        $row = SettingModel::where('key', self::PART_COD_KEY)->first();
        $saved = $row && $row->value ? json_decode($row->value, true) : null;
        $saved = is_array($saved) ? $saved : [];
        $percent = (int) ($saved['advance_percent'] ?? 20);

        return [
            'enabled' => (bool) ($saved['enabled'] ?? false),
            'advance_percent' => ($percent >= 1 && $percent <= 99) ? $percent : 20,
            'min_order' => isset($saved['min_order']) ? (float) $saved['min_order'] : null,
            'max_order' => isset($saved['max_order']) ? (float) $saved['max_order'] : null,
        ];
    }

    public function showLandingHero(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Landing page setting fetched successfully.',
            'data' => self::landingHero(),
        ]);
    }

    public function updateLandingHero(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mode' => 'required|in:seasonal,current',
            'link' => 'nullable|string|max:500',
            'desktop' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:8192',
            'mobile' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:8192',
        ]);

        $link = self::normalizedLandingLink($data['link'] ?? null);
        if ($link === false) {
            return response()->json([
                'success' => false,
                'message' => 'Enter a page path such as /shop, or a full http or https link.',
            ], 422);
        }

        $saved = self::landingHeroSaved();
        $saved['mode'] = $data['mode'];
        if ($request->exists('link')) {
            $saved['link'] = $link;
        }

        foreach (['desktop', 'mobile'] as $slot) {
            if (! $request->hasFile($slot)) {
                continue;
            }
            $file = $request->file($slot);
            $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');
            $path = $file->storeAs('upload/landing', $slot.'-'.now()->format('YmdHis').'-'.bin2hex(random_bytes(3)).'.'.$ext, 'public');
            if (! is_string($path) || $path === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'The image could not be saved. Please try again.',
                ], 500);
            }
            self::deleteLandingImage($saved[$slot] ?? null);
            $saved[$slot] = $path;
        }

        SettingModel::updateOrCreate(
            ['key' => self::LANDING_HERO_KEY],
            ['value' => json_encode($saved)]
        );

        return response()->json([
            'success' => true,
            'message' => $data['mode'] === 'current'
                ? 'The landing page is showing the current hero again.'
                : 'The landing page images and link are saved.',
            'data' => self::landingHero(),
        ]);
    }

    /**
     * Seasonal images until an admin switches back to the current hero.
     *
     * @return array{mode: 'seasonal'|'current', link: ?string, desktop_url: ?string, mobile_url: ?string}
     */
    public static function landingHero(): array
    {
        $saved = self::landingHeroSaved();
        $mode = ($saved['mode'] ?? null) === 'current' ? 'current' : 'seasonal';
        $link = self::normalizedLandingLink($saved['link'] ?? null);

        return [
            'mode' => $mode,
            'link' => $link === false ? null : $link,
            'desktop_url' => self::landingImageUrl($saved['desktop'] ?? null),
            'mobile_url' => self::landingImageUrl($saved['mobile'] ?? null),
        ];
    }

    /** @return array<string, mixed> */
    private static function landingHeroSaved(): array
    {
        $row = SettingModel::where('key', self::LANDING_HERO_KEY)->first();
        $saved = $row && $row->value ? json_decode($row->value, true) : null;

        return is_array($saved) ? $saved : [];
    }

    private static function landingImageUrl(mixed $path): ?string
    {
        if (! is_string($path) || $path === '' || ! str_starts_with($path, 'upload/landing/')) {
            return null;
        }

        return Storage::disk('public')->url($path);
    }

    private static function deleteLandingImage(mixed $path): void
    {
        if (is_string($path) && str_starts_with($path, 'upload/landing/') && Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }

    /** Null when empty, false when the value is not a safe link. */
    private static function normalizedLandingLink(mixed $link): string|false|null
    {
        if ($link === null) {
            return null;
        }
        $link = trim((string) $link);
        if ($link === '') {
            return null;
        }
        if (str_starts_with($link, '/') && ! str_starts_with($link, '//') && ! preg_match('/[\s\\\\]/', $link)) {
            return $link;
        }
        if (preg_match('#^https?://[^\s]+$#i', $link)) {
            return $link;
        }

        return false;
    }

    public function showAbandonedCart(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Abandoned cart settings fetched successfully.',
            'data' => [
                'discount_percent' => self::abandonedCartDiscount(),
                'validity_hours' => self::abandonedCartValidityHours(),
            ],
        ]);
    }

    public function updateAbandonedCart(Request $request): JsonResponse
    {
        $data = $request->validate([
            'discount_percent' => 'required|integer|min:1|max:100',
            'validity_hours' => 'nullable|integer|min:1|max:720',
        ]);

        $validity = (int) ($data['validity_hours'] ?? self::abandonedCartValidityHours());

        SettingModel::updateOrCreate(
            ['key' => self::ABANDONED_CART_KEY],
            ['value' => json_encode([
                'discount_percent' => (int) $data['discount_percent'],
                'validity_hours' => $validity,
            ])]
        );

        return response()->json([
            'success' => true,
            'message' => 'Abandoned cart discount saved.',
            'data' => [
                'discount_percent' => (int) $data['discount_percent'],
                'validity_hours' => $validity,
            ],
        ]);
    }

    public function showOrderAlerts(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Order alert recipients fetched successfully.',
            'data' => ['recipients' => self::orderAlertRecipients()],
        ]);
    }

    public function updateOrderAlerts(Request $request): JsonResponse
    {
        $data = $request->validate([
            'recipients' => 'present|array|max:20',
            'recipients.*.name' => 'required|string|max:80',
            'recipients.*.mobile' => 'required|string|max:20',
        ]);

        $recipients = [];
        $seen = [];
        foreach ($data['recipients'] as $index => $row) {
            $name = trim((string) $row['name']);
            $mobile = self::normalizeMobile((string) $row['mobile']);
            if ($name === '' || $mobile === null) {
                throw ValidationException::withMessages([
                    "recipients.$index.mobile" => ['Enter a name and a 10-digit mobile number.'],
                ]);
            }
            if (isset($seen[$mobile])) {
                throw ValidationException::withMessages([
                    "recipients.$index.mobile" => ['This mobile number is already in the list.'],
                ]);
            }
            $seen[$mobile] = true;
            $recipients[] = ['name' => $name, 'mobile' => $mobile];
        }

        SettingModel::updateOrCreate(
            ['key' => self::ORDER_ALERTS_KEY],
            ['value' => json_encode(['recipients' => $recipients])]
        );

        return response()->json([
            'success' => true,
            'message' => 'Order alert recipients saved.',
            'data' => ['recipients' => $recipients],
        ]);
    }

    /**
     * @return array<int, array{name: string, mobile: string}>
     */
    public static function orderAlertRecipients(): array
    {
        $row = SettingModel::where('key', self::ORDER_ALERTS_KEY)->first();
        $decoded = $row && ! empty($row->value) ? json_decode($row->value, true) : null;
        if (! is_array($decoded)) {
            return [];
        }

        $recipients = [];
        foreach ((array) ($decoded['recipients'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            $mobile = self::normalizeMobile((string) ($row['mobile'] ?? ''));
            if ($name === '' || $mobile === null) {
                continue;
            }
            $recipients[] = ['name' => $name, 'mobile' => $mobile];
        }

        return $recipients;
    }

    private static function normalizeMobile(string $mobile): ?string
    {
        $digits = preg_replace('/\D/', '', $mobile) ?? '';
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        return preg_match('/^[6-9]\d{9}$/', $digits) === 1 ? $digits : null;
    }

    public static function abandonedCartDiscount(): int
    {
        $row = SettingModel::where('key', self::ABANDONED_CART_KEY)->first();
        if (!$row || empty($row->value)) {
            return 10;
        }

        $decoded = json_decode($row->value, true);
        $percent = (int) ($decoded['discount_percent'] ?? 10);

        return ($percent >= 1 && $percent <= 100) ? $percent : 10;
    }

    /**
     * How long the 48h discount coupon stays valid. Default 4 hours (the original fixed window).
     */
    public static function abandonedCartValidityHours(): int
    {
        $row = SettingModel::where('key', self::ABANDONED_CART_KEY)->first();
        if (!$row || empty($row->value)) {
            return 4;
        }

        $decoded = json_decode($row->value, true);
        $hours = (int) ($decoded['validity_hours'] ?? 4);

        return ($hours >= 1 && $hours <= 720) ? $hours : 4;
    }

    public function showAnalytics(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Analytics settings fetched successfully.',
            'data' => self::analyticsPayload(),
        ]);
    }

    public function updateAnalytics(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ga4_enabled' => 'sometimes|boolean',
            'ga4_id' => 'nullable|string|max:32',
            'gtm_enabled' => 'sometimes|boolean',
            'gtm_id' => 'nullable|string|max:32',
            'meta_pixel_enabled' => 'sometimes|boolean',
            'meta_pixel_id' => 'nullable|string|max:32',
        ]);

        $current = self::analyticsPayload();
        $merged = array_merge($current, $data);

        $merged['ga4_id'] = self::nullableTrim($merged['ga4_id'] ?? null);
        $merged['gtm_id'] = self::nullableTrim($merged['gtm_id'] ?? null);
        $merged['meta_pixel_id'] = self::nullableTrim($merged['meta_pixel_id'] ?? null);
        $merged['ga4_enabled'] = (bool) ($merged['ga4_enabled'] ?? false);
        $merged['gtm_enabled'] = (bool) ($merged['gtm_enabled'] ?? false);
        $merged['meta_pixel_enabled'] = (bool) ($merged['meta_pixel_enabled'] ?? false);

        $errors = [];
        if ($merged['ga4_id'] !== null && !preg_match('/^G-[A-Z0-9]+$/i', $merged['ga4_id'])) {
            $errors['ga4_id'] = ['GA4 Measurement ID must look like G-XXXXXXXX.'];
        }
        if ($merged['gtm_id'] !== null && !preg_match('/^GTM-[A-Z0-9]+$/i', $merged['gtm_id'])) {
            $errors['gtm_id'] = ['GTM container ID must look like GTM-XXXXXXX.'];
        }
        if ($merged['meta_pixel_id'] !== null && !preg_match('/^\d{5,20}$/', $merged['meta_pixel_id'])) {
            $errors['meta_pixel_id'] = ['Meta Pixel ID must be a numeric ID.'];
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        // Normalize casing for Google IDs.
        if ($merged['ga4_id'] !== null) {
            $merged['ga4_id'] = strtoupper($merged['ga4_id']);
        }
        if ($merged['gtm_id'] !== null) {
            $merged['gtm_id'] = strtoupper($merged['gtm_id']);
        }

        SettingModel::updateOrCreate(
            ['key' => self::ANALYTICS_KEY],
            ['value' => json_encode($merged)]
        );

        Cache::forget(self::ANALYTICS_CACHE_KEY);

        return response()->json([
            'success' => true,
            'message' => 'Analytics settings updated successfully.',
            'data' => $merged,
        ]);
    }

    /**
     * Public-safe analytics config (IDs only when enabled).
     */
    public static function publicAnalytics(): array
    {
        return Cache::remember(self::ANALYTICS_CACHE_KEY, 3600, function () {
            $payload = self::analyticsPayload();

            return [
                'ga4_enabled' => $payload['ga4_enabled'] && !empty($payload['ga4_id']),
                'ga4_id' => ($payload['ga4_enabled'] && !empty($payload['ga4_id'])) ? $payload['ga4_id'] : null,
                'gtm_enabled' => $payload['gtm_enabled'] && !empty($payload['gtm_id']),
                'gtm_id' => ($payload['gtm_enabled'] && !empty($payload['gtm_id'])) ? $payload['gtm_id'] : null,
                'meta_pixel_enabled' => $payload['meta_pixel_enabled'] && !empty($payload['meta_pixel_id']),
                'meta_pixel_id' => ($payload['meta_pixel_enabled'] && !empty($payload['meta_pixel_id']))
                    ? $payload['meta_pixel_id']
                    : null,
            ];
        });
    }

    public static function defaultAnalytics(): array
    {
        return [
            'ga4_enabled' => false,
            'ga4_id' => null,
            'gtm_enabled' => false,
            'gtm_id' => null,
            'meta_pixel_enabled' => false,
            'meta_pixel_id' => null,
        ];
    }

    private static function analyticsPayload(): array
    {
        $row = SettingModel::where('key', self::ANALYTICS_KEY)->first();
        $defaults = self::defaultAnalytics();

        if (!$row || empty($row->value)) {
            return $defaults;
        }

        $decoded = json_decode($row->value, true);
        if (!is_array($decoded)) {
            return $defaults;
        }

        return [
            'ga4_enabled' => (bool) ($decoded['ga4_enabled'] ?? false),
            'ga4_id' => self::nullableTrim($decoded['ga4_id'] ?? null),
            'gtm_enabled' => (bool) ($decoded['gtm_enabled'] ?? false),
            'gtm_id' => self::nullableTrim($decoded['gtm_id'] ?? null),
            'meta_pixel_enabled' => (bool) ($decoded['meta_pixel_enabled'] ?? false),
            'meta_pixel_id' => self::nullableTrim($decoded['meta_pixel_id'] ?? null),
        ];
    }

    public function showShiprocket(): JsonResponse
    {
        $saved = self::shiprocketCredentials();

        return response()->json([
            'success' => true,
            'message' => 'Shiprocket settings fetched successfully.',
            'data' => [
                'email' => $saved['email'],
                'password_set' => $saved['password'] !== '',
                'pickup_location' => $saved['pickup_location'],
                'cargo_client_id' => $saved['cargo_client_id'],
                'cargo_access_token_set' => $saved['cargo_access_token'] !== '',
                'cargo_refresh_token_set' => $saved['cargo_refresh_token'] !== '',
                'configured' => $saved['email'] !== '' && $saved['password'] !== '' && $saved['pickup_location'] !== '',
                'cargo_configured' => $saved['cargo_access_token'] !== ''
                    && $saved['cargo_refresh_token'] !== ''
                    && $saved['cargo_client_id'] !== '',
            ],
        ]);
    }

    public function updateShiprocket(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email|max:255',
            'password' => 'nullable|string|max:255',
            'pickup_location' => 'required|string|max:100',
            'cargo_client_id' => 'nullable|string|max:100',
            'cargo_access_token' => 'nullable|string|max:500',
            'cargo_refresh_token' => 'nullable|string|max:500',
        ]);

        $current = self::shiprocketCredentials();
        $password = self::nullableTrim($data['password'] ?? null) ?? $current['password'];
        $cargoAccess = self::nullableTrim($data['cargo_access_token'] ?? null) ?? $current['cargo_access_token'];
        $cargoRefresh = self::nullableTrim($data['cargo_refresh_token'] ?? null) ?? $current['cargo_refresh_token'];

        if ($password === '') {
            throw ValidationException::withMessages([
                'password' => ['Shiprocket API password is required the first time you save.'],
            ]);
        }

        \App\services\ShiprocketService::forgetCachedToken($current['email'], $current['password']);
        \App\services\ShiprocketService::forgetCachedCargoToken($current['cargo_access_token'], $current['cargo_refresh_token']);

        $payload = [
            'email' => trim($data['email']),
            'password' => $password,
            'pickup_location' => trim($data['pickup_location']),
            'cargo_client_id' => self::nullableTrim($data['cargo_client_id'] ?? null) ?? '',
            'cargo_access_token' => $cargoAccess,
            'cargo_refresh_token' => $cargoRefresh,
        ];

        SettingModel::updateOrCreate(
            ['key' => self::SHIPROCKET_KEY],
            ['value' => json_encode($payload)]
        );

        return $this->showShiprocket();
    }

    /**
     * @return array{email:string,password:string,pickup_location:string,cargo_access_token:string,cargo_refresh_token:string,cargo_client_id:string}
     */
    public static function shiprocketCredentials(): array
    {
        $empty = [
            'email' => '',
            'password' => '',
            'pickup_location' => '',
            'cargo_access_token' => '',
            'cargo_refresh_token' => '',
            'cargo_client_id' => '',
        ];

        $row = SettingModel::where('key', self::SHIPROCKET_KEY)->first();
        if (!$row || empty($row->value)) {
            return $empty;
        }

        $decoded = json_decode($row->value, true);
        if (!is_array($decoded)) {
            return $empty;
        }

        foreach ($empty as $key => $value) {
            $empty[$key] = trim((string) ($decoded[$key] ?? ''));
        }

        return $empty;
    }

    public function showEmail(): JsonResponse
    {
        $config = self::emailConfig();

        return response()->json([
            'success' => true,
            'message' => 'Email settings fetched successfully.',
            'data' => [
                'mailer' => $config['mailer'],
                'host' => $config['host'],
                'port' => $config['port'],
                'encryption' => $config['encryption'],
                'username' => $config['username'],
                'password_set' => $config['password'] !== '',
                'from_address' => $config['from_address'],
                'from_name' => $config['from_name'],
                'verify_peer' => $config['verify_peer'],
                'configured' => $config['host'] !== '' && $config['from_address'] !== '',
            ],
        ]);
    }

    public function updateEmail(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mailer' => 'required|in:smtp,log',
            'host' => 'required|string|max:255',
            'port' => 'required|integer|min:1|max:65535',
            'encryption' => 'required|in:tls,ssl,none',
            'username' => 'nullable|string|max:255',
            'password' => 'nullable|string|max:255',
            'from_address' => 'required|email|max:255',
            'from_name' => 'required|string|max:255',
            'verify_peer' => 'sometimes|boolean',
        ]);

        $current = self::emailConfig();
        $password = self::nullableTrim($data['password'] ?? null) ?? $current['password'];

        $payload = [
            'mailer' => $data['mailer'],
            'host' => trim($data['host']),
            'port' => (int) $data['port'],
            'encryption' => $data['encryption'],
            'username' => self::nullableTrim($data['username'] ?? null) ?? '',
            'password' => $password,
            'from_address' => trim($data['from_address']),
            'from_name' => trim($data['from_name']),
            'verify_peer' => array_key_exists('verify_peer', $data) ? (bool) $data['verify_peer'] : $current['verify_peer'],
        ];

        SettingModel::updateOrCreate(
            ['key' => self::EMAIL_KEY],
            ['value' => json_encode($payload)]
        );

        self::applyEmailConfig($payload);
        Mail::purge();

        return $this->showEmail();
    }

    public function sendTestEmail(Request $request): JsonResponse
    {
        $data = $request->validate([
            'to' => 'required|email|max:255',
        ]);

        $config = self::emailConfig();
        self::applyEmailConfig($config);
        Mail::purge();

        $to = trim($data['to']);
        $body = implode("\n", [
            'This is a test email from Haneri Admin.',
            '',
            'Sent at: ' . now()->toDateTimeString(),
            'Mailer: ' . $config['mailer'],
            'SMTP Host: ' . $config['host'] . ':' . $config['port'] . ' (' . $config['encryption'] . ')',
            'From: ' . $config['from_name'] . ' <' . $config['from_address'] . '>',
        ]);

        try {
            Mail::raw($body, function ($message) use ($to) {
                $message->to($to)->subject('Haneri — Test Email');
            });

            return response()->json([
                'success' => true,
                'message' => "Test email sent to {$to}.",
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to send test email: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * @return array{mailer:string,host:string,port:int,encryption:string,username:string,password:string,from_address:string,from_name:string,verify_peer:bool}
     */
    public static function emailConfig(): array
    {
        $defaults = [
            'mailer' => (string) config('mail.default', 'smtp'),
            'host' => (string) config('mail.mailers.smtp.host', ''),
            'port' => (int) config('mail.mailers.smtp.port', 587),
            'encryption' => (string) (config('mail.mailers.smtp.encryption') ?: 'none'),
            'username' => (string) (config('mail.mailers.smtp.username') ?? ''),
            'password' => (string) (config('mail.mailers.smtp.password') ?? ''),
            'from_address' => (string) config('mail.from.address', ''),
            'from_name' => (string) config('mail.from.name', 'Haneri'),
            'verify_peer' => (bool) config('mail.mailers.smtp.stream.ssl.verify_peer', true),
        ];

        $row = SettingModel::where('key', self::EMAIL_KEY)->first();
        if (! $row || empty($row->value)) {
            return $defaults;
        }

        $decoded = json_decode($row->value, true);
        if (! is_array($decoded)) {
            return $defaults;
        }

        return [
            'mailer' => in_array($decoded['mailer'] ?? '', ['smtp', 'log'], true) ? $decoded['mailer'] : $defaults['mailer'],
            'host' => trim((string) ($decoded['host'] ?? $defaults['host'])),
            'port' => (int) ($decoded['port'] ?? $defaults['port']),
            'encryption' => in_array($decoded['encryption'] ?? '', ['tls', 'ssl', 'none'], true) ? $decoded['encryption'] : $defaults['encryption'],
            'username' => trim((string) ($decoded['username'] ?? $defaults['username'])),
            'password' => (string) ($decoded['password'] ?? $defaults['password']),
            'from_address' => trim((string) ($decoded['from_address'] ?? $defaults['from_address'])),
            'from_name' => trim((string) ($decoded['from_name'] ?? $defaults['from_name'])),
            'verify_peer' => array_key_exists('verify_peer', $decoded) ? (bool) $decoded['verify_peer'] : $defaults['verify_peer'],
        ];
    }

    /**
     * Apply saved email settings to Laravel's runtime mail config.
     *
     * @param  array<string, mixed>|null  $override
     */
    public static function applyEmailConfig(?array $override = null): void
    {
        if ($override === null) {
            $row = SettingModel::where('key', self::EMAIL_KEY)->first();
            if (! $row || empty($row->value)) {
                return;
            }
            $config = self::emailConfig();
        } else {
            $config = $override;
        }

        $encryption = $config['encryption'] === 'none' ? null : $config['encryption'];
        $port = (int) $config['port'];
        $scheme = ($encryption === 'ssl' || $port === 465) ? 'smtps' : 'smtp';
        $verifyPeer = (bool) ($config['verify_peer'] ?? true);

        $mailUrl = null;
        if (! $verifyPeer) {
            $auth = $config['username'] !== ''
                ? rawurlencode($config['username']) . ($config['password'] !== '' ? ':' . rawurlencode($config['password']) : '') . '@'
                : '';
            $mailUrl = sprintf('%s://%s%s:%d?verify_peer=0', $scheme, $auth, $config['host'], $port);
        }

        config([
            'mail.default' => $config['mailer'],
            'mail.mailers.smtp.scheme' => $scheme,
            'mail.mailers.smtp.url' => $mailUrl,
            'mail.mailers.smtp.host' => $config['host'],
            'mail.mailers.smtp.port' => $port,
            'mail.mailers.smtp.encryption' => $encryption,
            'mail.mailers.smtp.username' => $config['username'] !== '' ? $config['username'] : null,
            'mail.mailers.smtp.password' => $config['password'] !== '' ? $config['password'] : null,
            'mail.mailers.smtp.stream.ssl.verify_peer' => $verifyPeer,
            'mail.mailers.smtp.stream.ssl.verify_peer_name' => $verifyPeer,
            'mail.from.address' => $config['from_address'],
            'mail.from.name' => $config['from_name'],
        ]);
    }

    private static function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);
        return $trimmed === '' ? null : $trimmed;
    }
}
