<?php

namespace App\Http\Controllers;

use App\Models\WhatsAppLog;
use Illuminate\Http\Request;

class WhatsAppLogController extends Controller
{
    public function fetch(Request $request)
    {
        try {
            $limit = max(1, min(100, (int) $request->input('limit', 20)));
            $offset = max(0, (int) $request->input('offset', 0));
            $status = strtolower(trim((string) $request->input('status', '')));
            $purpose = trim((string) $request->input('purpose', ''));
            $search = trim((string) $request->input('search', ''));

            $query = WhatsAppLog::query()->with(['recipientUser:id,name,email,mobile']);

            if (in_array($status, ['sent', 'failed', 'skipped'], true)) {
                $query->where('status', $status);
            }

            if ($purpose !== '') {
                $query->where('purpose', $purpose);
            }

            if ($search !== '') {
                $like = '%'.$search.'%';
                $query->where(function ($builder) use ($like) {
                    $builder
                        ->where('recipient_mobile', 'like', $like)
                        ->orWhere('template', 'like', $like)
                        ->orWhere('purpose', 'like', $like)
                        ->orWhere('error_message', 'like', $like)
                        ->orWhere('message_preview', 'like', $like)
                        ->orWhere('related_id', 'like', $like)
                        ->orWhere('provider_message_id', 'like', $like);
                });
            }

            $total = (clone $query)->count();
            $purposes = WhatsAppLog::query()
                ->whereNotNull('purpose')
                ->where('purpose', '!=', '')
                ->distinct()
                ->orderBy('purpose')
                ->pluck('purpose')
                ->values()
                ->all();

            $records = $query->orderByDesc('id')
                ->offset($offset)
                ->limit($limit)
                ->get()
                ->map(function (WhatsAppLog $row) {
                    return [
                        'id' => $row->id,
                        'recipient_mobile' => $row->recipient_mobile,
                        'recipient_user_id' => $row->recipient_user_id,
                        'recipient_name' => $row->recipientUser?->name,
                        'template' => $row->template,
                        'purpose' => $row->purpose,
                        'status' => $row->status,
                        'provider_message_id' => $row->provider_message_id,
                        'error_message' => $row->error_message,
                        'message_preview' => $row->message_preview,
                        'related_type' => $row->related_type,
                        'related_id' => $row->related_id,
                        'metadata' => $row->metadata,
                        'sent_at' => optional($row->sent_at)->toIso8601String(),
                        'created_at' => optional($row->created_at)->toIso8601String(),
                    ];
                })
                ->values()
                ->all();

            return response()->json([
                'code' => 200,
                'success' => true,
                'message' => 'WhatsApp logs fetched successfully.',
                'data' => [
                    'records' => $records,
                    'total' => $total,
                    'limit' => $limit,
                    'offset' => $offset,
                    'purposes' => $purposes,
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 500,
                'success' => false,
                'message' => 'Unable to load WhatsApp logs.',
                'data' => ['error' => $e->getMessage()],
            ], 500);
        }
    }
}
