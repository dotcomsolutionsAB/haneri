<?php

namespace App\services;

use App\Http\Controllers\SettingController;
use App\Models\ProductVariantModel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Part COD: a percentage of the order is paid online, the courier collects the rest.
 * The single source of truth for who may use it and how the amount is split.
 */
class PartCodService
{
    public function __construct(private DelhiveryService $delhivery)
    {
    }

    /**
     * Split the final payable amount. The balance is a whole rupee because Delhivery's
     * multi-box COD total is an integer, so any paise are paid online.
     *
     * @return array{advance: float, balance: float}
     */
    public static function split(float $total, float $percent): array
    {
        $total = round($total, 2);
        $balance = (float) round($total * (1 - ($percent / 100)));

        return [
            'advance' => round($total - $balance, 2),
            'balance' => $balance,
        ];
    }

    /**
     * Everything except the pincode, which needs a call to Delhivery.
     *
     * @param  array<int, int|null>  $variantIds  one entry per cart line
     */
    public function orderProblem(float $total, array $variantIds): ?string
    {
        $settings = SettingController::partCod();
        if (! $settings['enabled']) {
            return 'Part COD is not available right now.';
        }
        if ($settings['min_order'] !== null && $total < $settings['min_order']) {
            return 'Part COD is available on orders of ₹' . number_format($settings['min_order']) . ' or more.';
        }
        if ($settings['max_order'] !== null && $total > $settings['max_order']) {
            return 'Part COD is available on orders up to ₹' . number_format($settings['max_order']) . '.';
        }

        $split = self::split($total, $settings['advance_percent']);
        if ($split['advance'] < 1 || $split['balance'] < 1) {
            return 'This order is too small for Part COD.';
        }

        $ids = array_values(array_unique(array_filter($variantIds)));
        $everyLineHasVariant = $variantIds !== [] && count(array_filter($variantIds)) === count($variantIds);
        $allowed = $ids === [] ? 0 : ProductVariantModel::whereIn('id', $ids)->where('is_cod', 1)->count();
        if (! $everyLineHasVariant || $allowed !== count($ids)) {
            return 'Part COD is not available for one or more items in your cart.';
        }

        return null;
    }

    /** Null when Delhivery confirms COD for the pincode. Anything unclear counts as "no". */
    public function pincodeProblem(?string $pincode): ?string
    {
        $pincode = trim((string) $pincode);
        if (! preg_match('/^[1-9]\d{5}$/', $pincode)) {
            return 'Enter a valid delivery pincode to use Part COD.';
        }

        $allowed = $this->pincodeAllowsCod($pincode);
        if ($allowed === null) {
            return 'Part COD could not be checked for your pincode right now. Please pay online or try again.';
        }

        return $allowed ? null : 'Part COD is not available at your pincode.';
    }

    /** True / false as answered by Delhivery, null when it could not be checked. */
    private function pincodeAllowsCod(string $pincode): ?bool
    {
        $key = 'part_cod.pincode.' . $pincode;
        $cached = Cache::get($key);
        if ($cached === 'Y' || $cached === 'N') {
            return $cached === 'Y';
        }

        $response = $this->delhivery->checkPincodeServiceability($pincode);
        if (! is_array($response) || isset($response['error']) || ! is_array($response['delivery_codes'] ?? null)) {
            Log::warning('Part COD pincode check failed', ['pincode' => $pincode]);

            return null;
        }

        $allowed = false;
        foreach ($response['delivery_codes'] as $row) {
            $postal = is_array($row) ? ($row['postal_code'] ?? []) : [];
            if ((string) ($postal['pin'] ?? '') !== $pincode) {
                continue;
            }
            $embargo = strcasecmp(trim((string) ($postal['remarks'] ?? '')), 'Embargo') === 0;
            $allowed = ! $embargo && strtoupper((string) ($postal['cod'] ?? 'N')) === 'Y';
            break;
        }

        Cache::put($key, $allowed ? 'Y' : 'N', now()->addHours(6));

        return $allowed;
    }
}
