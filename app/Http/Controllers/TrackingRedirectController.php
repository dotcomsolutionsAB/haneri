<?php

namespace App\Http\Controllers;

use App\services\ShipmentTrackingService;
use Illuminate\Http\JsonResponse;

class TrackingRedirectController extends Controller
{
    /**
     * Resolve a courier tracking URL for an AWB.
     * Used by the storefront /track/{awb} page (WhatsApp "Track order" buttons).
     */
    public function show(string $awb, ShipmentTrackingService $tracking): JsonResponse
    {
        $awb = trim($awb);
        if ($awb === '' || strlen($awb) > 64 || ! preg_match('/^[A-Za-z0-9_-]+$/', $awb)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid tracking number.',
            ], 422);
        }

        $url = $tracking->publicTrackingUrl($awb);
        if ($url === null) {
            return response()->json([
                'success' => false,
                'message' => 'No shipment found for this tracking number.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'awb' => $awb,
                'url' => $url,
            ],
        ]);
    }
}
