<?php

namespace App\Http\Controllers;

use App\Models\ShipmentWebhookLog;
use App\services\ShipmentTrackingService;
use Illuminate\Http\Request;

class ShipmentWebhookController extends Controller
{
    public function delhivery(Request $request, ShipmentTrackingService $tracking)
    {
        $body = $request->json()->all();
        if ($body === []) {
            $body = $request->all();
        }

        $meta = $this->extractDelhiveryMeta($body);

        // Delhivery's Tracking PUSH API posts one scan and expects 200.
        // Their setup asks for an authorization header, which we give them as "Token <secret>".
        if (! $this->tokenOk((string) config('services.delhivery.webhook_token'), $this->presentedToken($request))) {
            $this->logPush('delhivery', $request, $meta, $body, false, 0, 0, 'Unauthorized.');

            return response()->json([
                'success' => false,
                'message' => 'Unauthorized.',
            ], 401);
        }

        try {
            $result = $tracking->applyScans($tracking->scansFromDelhivery($body));
            $matchedCount = is_array($result['matched']) ? count($result['matched']) : (int) $result['matched'];
            $emailedCount = is_array($result['emailed']) ? count($result['emailed']) : (int) (! empty($result['emailed']));

            $this->logPush('delhivery', $request, $meta, $body, true, $matchedCount, $emailedCount, null);

            return response()->json([
                'success' => true,
                'matched' => $result['matched'],
                'emailed' => $result['emailed'],
            ]);
        } catch (\Throwable $e) {
            $this->logPush('delhivery', $request, $meta, $body, true, 0, 0, $e->getMessage());
            throw $e;
        }
    }

    public function shiprocket(Request $request, ShipmentTrackingService $tracking)
    {
        $body = $request->all();
        $meta = [
            'awb' => isset($body['awb']) ? trim((string) $body['awb']) : null,
            'reference_no' => isset($body['order_id']) ? trim((string) $body['order_id']) : null,
            'status' => isset($body['current_status']) ? trim((string) $body['current_status']) : null,
            'status_type' => null,
            'status_location' => isset($body['current_location']) ? trim((string) $body['current_location']) : null,
            'status_datetime' => isset($body['current_timestamp']) ? trim((string) $body['current_timestamp']) : null,
        ];

        $given = (string) $request->header('x-api-key', '');
        if (! $this->tokenOk((string) config('services.shiprocket.webhook_token'), $given)) {
            $this->logPush('shiprocket', $request, $meta, $body, false, 0, 0, 'Unauthorized.');

            return response()->json([
                'success' => false,
                'message' => 'Unauthorized.',
            ], 401);
        }

        try {
            $scan = $tracking->scanFromShiprocketWebhook($body);
            if (! $scan) {
                $this->logPush('shiprocket', $request, $meta, $body, true, 0, 0, null);

                return response()->json([
                    'success' => true,
                    'matched' => false,
                ]);
            }

            $result = $tracking->applyAwb($scan);
            $matchedCount = is_array($result['matched']) ? count($result['matched']) : (int) (! empty($result['matched']));
            $emailedCount = is_array($result['emailed']) ? count($result['emailed']) : (int) (! empty($result['emailed']));

            $this->logPush('shiprocket', $request, $meta, $body, true, $matchedCount, $emailedCount, null);

            return response()->json([
                'success' => true,
                'matched' => $result['matched'],
                'emailed' => $result['emailed'],
            ]);
        } catch (\Throwable $e) {
            $this->logPush('shiprocket', $request, $meta, $body, true, 0, 0, $e->getMessage());
            throw $e;
        }
    }

    public function fetch(Request $request)
    {
        try {
            $limit = max(1, min(100, (int) $request->input('limit', 20)));
            $offset = max(0, (int) $request->input('offset', 0));
            $provider = strtolower(trim((string) $request->input('provider', '')));
            $authorized = $request->input('authorized', '');
            $search = trim((string) $request->input('search', ''));

            $query = ShipmentWebhookLog::query();

            if (in_array($provider, ['delhivery', 'shiprocket'], true)) {
                $query->where('provider', $provider);
            }

            if ($authorized === '1' || $authorized === true || $authorized === 'true') {
                $query->where('authorized', true);
            } elseif ($authorized === '0' || $authorized === false || $authorized === 'false') {
                $query->where('authorized', false);
            }

            if ($search !== '') {
                $like = '%'.$search.'%';
                $query->where(function ($builder) use ($like) {
                    $builder
                        ->where('awb', 'like', $like)
                        ->orWhere('reference_no', 'like', $like)
                        ->orWhere('status', 'like', $like)
                        ->orWhere('status_location', 'like', $like)
                        ->orWhere('error_message', 'like', $like);
                });
            }

            $total = (clone $query)->count();
            $records = $query->orderByDesc('id')
                ->offset($offset)
                ->limit($limit)
                ->get()
                ->map(function (ShipmentWebhookLog $row) {
                    return [
                        'id' => $row->id,
                        'provider' => $row->provider,
                        'awb' => $row->awb,
                        'reference_no' => $row->reference_no,
                        'status' => $row->status,
                        'status_type' => $row->status_type,
                        'status_location' => $row->status_location,
                        'status_datetime' => $row->status_datetime,
                        'authorized' => (bool) $row->authorized,
                        'matched' => (int) $row->matched,
                        'emailed' => (int) $row->emailed,
                        'ip_address' => $row->ip_address,
                        'error_message' => $row->error_message,
                        'payload' => $row->payload,
                        'created_at' => optional($row->created_at)->toIso8601String(),
                    ];
                })
                ->values()
                ->all();

            return response()->json([
                'code' => 200,
                'success' => true,
                'message' => 'Shipment webhook logs fetched successfully.',
                'data' => [
                    'records' => $records,
                    'total' => $total,
                    'limit' => $limit,
                    'offset' => $offset,
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 500,
                'success' => false,
                'message' => 'Unable to load shipment webhook logs.',
                'data' => ['error' => $e->getMessage()],
            ], 500);
        }
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, ?string>
     */
    private function extractDelhiveryMeta(array $body): array
    {
        $shipment = is_array($body['Shipment'] ?? null) ? $body['Shipment'] : $body;
        $statusObj = is_array($shipment['Status'] ?? null) ? $shipment['Status'] : [];

        return [
            'awb' => $this->nullableString($shipment['AWB'] ?? $shipment['Waybill'] ?? null),
            'reference_no' => $this->nullableString($shipment['ReferenceNo'] ?? null),
            'status' => $this->nullableString($statusObj['Status'] ?? ($shipment['Status'] ?? null)),
            'status_type' => $this->nullableString($statusObj['StatusType'] ?? null),
            'status_location' => $this->nullableString($statusObj['StatusLocation'] ?? null),
            'status_datetime' => $this->nullableString($statusObj['StatusDateTime'] ?? null),
        ];
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null || is_array($value) || is_object($value)) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param  array<string, ?string>  $meta
     * @param  array<string, mixed>  $payload
     */
    private function logPush(
        string $provider,
        Request $request,
        array $meta,
        array $payload,
        bool $authorized,
        int $matched,
        int $emailed,
        ?string $errorMessage
    ): void {
        try {
            ShipmentWebhookLog::create([
                'provider' => $provider,
                'awb' => $meta['awb'] ?? null,
                'reference_no' => $meta['reference_no'] ?? null,
                'status' => $meta['status'] ?? null,
                'status_type' => $meta['status_type'] ?? null,
                'status_location' => $meta['status_location'] ?? null,
                'status_datetime' => $meta['status_datetime'] ?? null,
                'authorized' => $authorized,
                'matched' => $matched,
                'emailed' => $emailed,
                'ip_address' => $request->ip(),
                'error_message' => $errorMessage,
                'payload' => $payload,
            ]);
        } catch (\Throwable $e) {
            // Never let logging break webhook handling.
        }
    }

    private function presentedToken(Request $request): string
    {
        $authorization = trim((string) $request->header('Authorization', ''));
        if ($authorization !== '') {
            if (preg_match('/^(?:Bearer|Token)\s+(\S+)/i', $authorization, $match)) {
                return $match[1];
            }

            return $authorization;
        }

        $header = trim((string) $request->header('X-Webhook-Token', ''));
        if ($header !== '') {
            return $header;
        }

        return trim((string) ($request->query('token', $request->input('token', ''))));
    }

    private function tokenOk(string $configured, string $given): bool
    {
        return $configured !== '' && $given !== '' && hash_equals($configured, $given);
    }
}
