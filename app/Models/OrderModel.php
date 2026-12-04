<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\OrderShipment;

class OrderModel extends Model
{
    //
    protected $table = 't_orders';

    protected $fillable = [
        'user_id',
        'invoice_id',
        'total_amount',
        'status',
        'payment_status',
        'delivery_status',
        'shipping_address',
        'source',
        'attribution',
        'shipping_charge',
        'coupon_code',
        'discount_amount',
        'razorpay_order_id',
        'mail_sent_at',
        'admin_whatsapp_sent_at',
    ];

    protected $casts = [
        'mail_sent_at' => 'datetime',
        'admin_whatsapp_sent_at' => 'datetime',
        'refunded_at' => 'datetime',
        'refund_amount' => 'decimal:2',
        'attribution' => 'array',
    ];

     /**
     * Relation to the User table
     * Foreign Key: user_id (on Order table)
     * Primary Key: id (on User table)
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'id'); // user_id references id in User table
    }

     /**
     * Relation to the OrderItem table
     * Foreign Key: order_id (on OrderItem table)
     * Primary Key: id (on Order table)
     */
    public function items()
    {
        return $this->hasMany(OrderItemModel::class, 'order_id', 'id'); // order_id references id in Order table
    }
    
    // 🔹 NEW: link to t_uploads (invoice file)
    public function invoiceFile()
    {
        return $this->belongsTo(UploadModel::class, 'invoice_id', 'id');
    }

    // Relationship: Each order has many payments
    public function payments()
    {
        return $this->hasMany(PaymentModel::class, 'order_id');
    }

    public function shipments()
    {
        return $this->hasMany(OrderShipment::class, 'order_id', 'id');
    }
    public function latestShipment()
    {
        return $this->hasOne(OrderShipment::class, 'order_id')->latestOfMany();
    }

}
