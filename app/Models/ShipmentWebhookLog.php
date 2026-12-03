<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShipmentWebhookLog extends Model
{
    protected $table = 'shipment_webhook_logs';

    protected $fillable = [
        'provider',
        'awb',
        'reference_no',
        'status',
        'status_type',
        'status_location',
        'status_datetime',
        'authorized',
        'matched',
        'emailed',
        'ip_address',
        'error_message',
        'payload',
    ];

    protected $casts = [
        'authorized' => 'boolean',
        'matched' => 'integer',
        'emailed' => 'integer',
        'payload' => 'array',
    ];
}
