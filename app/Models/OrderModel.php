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
        'payment_mode',
        'advance_amount',
        'balance_amount',
        'balance_collected_at',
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
        'advance_amount' => 'decimal:2',
        'balance_amount' => 'decimal:2',
        'balance_collected_at' => 'datetime',
    ];

    public const MODE_PART_COD = 'part_cod';
    public const PARTIALLY_PAID = 'partially_paid';

    public function isPartCod(): bool
    {
        return $this->payment_mode === self::MODE_PART_COD;
    }

    /** Part COD order whose advance is paid and whose balance is still to be received. */
    public function isPartiallyPaid(): bool
    {
        return $this->isPartCod() && $this->payment_status === self::PARTIALLY_PAID;
    }

    /** The online payment this order needed has been received (in full, or the Part COD advance). */
    public function isConfirmedByPayment(): bool
    {
        return $this->payment_status === 'paid' || $this->isPartiallyPaid();
    }

    /** "Partially paid" rather than the stored value, for emails and invoices. */
    public function paymentStatusLabel(): string
    {
        return ucfirst(str_replace('_', ' ', strtolower((string) ($this->payment_status ?: 'pending'))));
    }

    /** What Razorpay should charge for this order. */
    public function onlineAmount(): float
    {
        return round((float) ($this->isPartCod() ? $this->advance_amount : $this->total_amount), 2);
    }

    /** What the courier must collect at the door. */
    public function courierCodAmount(): float
    {
        if ($this->payment_status === 'paid') {
            return 0.0;
        }

        return round((float) ($this->isPartCod() ? $this->balance_amount : $this->total_amount), 2);
    }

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
