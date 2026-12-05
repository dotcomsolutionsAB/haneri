<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppLog extends Model
{
    protected $table = 'whatsapp_logs';

    protected $fillable = [
        'recipient_mobile',
        'recipient_user_id',
        'template',
        'purpose',
        'status',
        'provider_message_id',
        'error_message',
        'message_preview',
        'related_type',
        'related_id',
        'metadata',
        'sent_at',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'metadata' => 'array',
    ];

    public function recipientUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }

    /**
     * @param  array{
     *   recipient_user_id?: int|null,
     *   template?: string|null,
     *   purpose?: string|null,
     *   provider_message_id?: string|null,
     *   error_message?: string|null,
     *   message_preview?: string|null,
     *   related_type?: string|null,
     *   related_id?: string|int|null,
     *   metadata?: array<string, mixed>|null,
     *   sent_at?: \DateTimeInterface|null
     * }  $options
     */
    public static function record(
        string $recipientMobile,
        string $status,
        array $options = []
    ): self {
        return self::create([
            'recipient_mobile' => $recipientMobile,
            'recipient_user_id' => $options['recipient_user_id'] ?? null,
            'template' => $options['template'] ?? null,
            'purpose' => $options['purpose'] ?? null,
            'status' => $status,
            'provider_message_id' => $options['provider_message_id'] ?? null,
            'error_message' => $options['error_message'] ?? null,
            'message_preview' => $options['message_preview'] ?? null,
            'related_type' => $options['related_type'] ?? null,
            'related_id' => isset($options['related_id']) ? (string) $options['related_id'] : null,
            'metadata' => $options['metadata'] ?? null,
            'sent_at' => $options['sent_at'] ?? now(),
        ]);
    }
}
