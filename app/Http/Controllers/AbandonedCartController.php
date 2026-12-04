<?php

namespace App\Http\Controllers;

use App\services\AbandonedCartService;
use App\Support\SimpleXlsx;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AbandonedCartController extends Controller
{
    public function index(Request $request, AbandonedCartService $carts): JsonResponse
    {
        $limit = min(100, max(1, (int) $request->input('limit', 15)));
        $offset = max(0, (int) $request->input('offset', 0));
        $search = trim((string) $request->input('search', ''));

        return response()->json([
            'success' => true,
            'message' => 'Abandoned carts fetched successfully.',
            'data' => $carts->paginate($search, $limit, $offset),
        ]);
    }

    public function exportExcel(Request $request, AbandonedCartService $carts): Response
    {
        $search = trim((string) $request->input('search', ''));
        $result = $carts->paginate($search, 10000, 0);
        $records = $result['records'] ?? [];

        $statusLabels = [
            'not_sent' => 'Not sent',
            'first_sent' => '1st sent',
            'second_sent' => '2nd sent',
            'third_sent' => '3rd sent (offer)',
            'guest' => 'Guest',
            'ordered' => 'Ordered',
        ];

        $headers = [
            'Customer',
            'Email',
            'Guest',
            'Items',
            'Qty',
            'Value (INR)',
            'Last Activity',
            'Source',
            'Campaign',
            'Reminder Status',
            'Coupon Code',
        ];

        $rows = [];
        foreach ($records as $row) {
            $itemSummary = collect($row['items'] ?? [])
                ->map(fn ($i) => ($i['name'] ?? 'Product')
                    . (! empty($i['variant']) ? ' (' . $i['variant'] . ')' : '')
                    . ' x ' . ($i['quantity'] ?? 1))
                ->implode('; ');

            $rows[] = [
                (string) ($row['customer_name'] ?? ''),
                (string) ($row['email'] ?? ''),
                ! empty($row['is_guest']) ? 'Yes' : 'No',
                $itemSummary,
                (int) ($row['quantity'] ?? 0),
                (float) ($row['value'] ?? 0),
                ! empty($row['last_activity'])
                    ? \Carbon\Carbon::parse($row['last_activity'])->timezone(config('app.timezone'))->format('d M Y, h:i A')
                    : '',
                (string) ($row['traffic_source'] ?? ''),
                (string) ($row['attribution']['utm_campaign'] ?? ''),
                $statusLabels[$row['status'] ?? ''] ?? (string) ($row['status'] ?? ''),
                (string) ($row['coupon_code'] ?? ''),
            ];
        }

        return SimpleXlsx::download(
            'haneri-abandoned-carts-' . now()->format('Y-m-d') . '.xlsx',
            'Abandoned Carts',
            $headers,
            $rows
        );
    }
}
