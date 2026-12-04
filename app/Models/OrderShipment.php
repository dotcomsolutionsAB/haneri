<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderShipment extends Model
{
    protected $table = 't_order_shipments';

    protected $fillable = [
        'order_id',
        'user_id',
        'courier',
        'status',
        'carrier_status',
        'carrier_status_at',
        'status_location',
        'milestones_sent',
        'customer_name',
        'customer_phone',
        'customer_email',
        'shipping_address',
        'shipping_pin',
        'shipping_city',
        'shipping_state',
        'payment_mode',
        'total_amount',
        'cod_amount',
        'quantity',
        'weight',
        'products_description',
        'pickup_name',
        'pickup_address',
        'pickup_pin',
        'pickup_city',
        'pickup_state',
        'pickup_phone',
        'awb_no',
        'courier_reference',
        'request_payload',
        'response_payload',
        'error_message',
        'booked_at',
        // New columns you added
        'seller_name',
        'seller_address',
        'seller_invoice',
        'shipment_length',
        'shipment_width',
        'shipment_height',
        'shipping_mode',
        'service_level',
        'address_type',
        'return_pin',
        'return_city',
        'return_state',
        'return_phone',
        'return_address',
        'return_country',
        
        'delivered_at',
        'cancelled_at',
    ];

    protected $casts = [
        'request_payload'  => 'array',
        'response_payload' => 'array',
        'milestones_sent'  => 'array',
        'booked_at'        => 'datetime',
        'carrier_status_at'=> 'datetime',
        'delivered_at'     => 'datetime',
        'cancelled_at'     => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saved(function (OrderShipment $shipment) {
            $awb = trim((string) $shipment->awb_no);
            if ($awb === '') {
                return;
            }
            if (! $shipment->wasRecentlyCreated && ! $shipment->wasChanged('awb_no')) {
                return;
            }
            $sent = is_array($shipment->milestones_sent) ? $shipment->milestones_sent : [];
            if (array_intersect(['ready_for_dispatch', 'dispatched'], $sent)) {
                return;
            }
            if (in_array(strtolower((string) $shipment->status), ['cancelled', 'delivered'], true)) {
                return;
            }

            try {
                app(\App\services\ShipmentTrackingService::class)->notifyReadyForDispatch($shipment);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Ready for dispatch notification failed', [
                    'shipment_id' => $shipment->id,
                    'order_id' => $shipment->order_id,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    public function order()
    {
        return $this->belongsTo(OrderModel::class, 'order_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
    
}
