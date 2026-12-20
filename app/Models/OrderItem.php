<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class OrderItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'product_id',
        'shop_product_id',
        'product_name',
        'quantity',
        'accepted_quantity',
        'rejected_quantity',
        'status',
        'rejection_reason',
        'unit_price',
        'total_item_price',
        'commission_rate',
        'commission_amount',
        'attributes',
        'customer_decision',
        'customer_approval_expires_at',
        'customer_decided_at',
        'customer_approval_reminded_at',
        'fulfillment_status',
        'delivered_quantity',
        'returned_quantity',
        'shop_cancellation_quantity',
        'shop_cancellation_reason',
        'shop_cancellation_status',
        'shop_cancellation_requested_at',
        'shop_cancellation_reviewed_at',
        'delivery_failure_quantity',
        'delivery_failure_reason',
        'delivery_failure_responsibility',
        'delivery_failure_status',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'accepted_quantity' => 'integer',
        'rejected_quantity' => 'integer',
        'delivered_quantity' => 'integer',
        'returned_quantity' => 'integer',
        'shop_cancellation_quantity' => 'integer',
        'delivery_failure_quantity' => 'integer',
        'unit_price' => 'decimal:2',
        'total_item_price' => 'decimal:2',
        'commission_rate' => 'decimal:4',
        'commission_amount' => 'decimal:2',
        'attributes' => 'array',
        'customer_approval_expires_at' => 'datetime',
        'customer_decided_at' => 'datetime',
        'customer_approval_reminded_at' => 'datetime',
        'shop_cancellation_requested_at' => 'datetime',
        'shop_cancellation_reviewed_at' => 'datetime',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function shopProduct()
    {
        return $this->belongsTo(ShopProduct::class);
    }

    public function returnItems()
    {
        return $this->hasMany(OrderReturnItem::class);
    }
    public function reviews()
    {
        return $this->hasMany(Review::class);
    }
}