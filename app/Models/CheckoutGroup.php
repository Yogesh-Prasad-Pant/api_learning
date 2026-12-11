<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CheckoutGroup extends Model
{
    protected $fillable = [
        'checkout_id',
        'payment_method',
        'status',
        'subtotal',
        'shipping_cost',
        'discount_amount',
        'total_amount',
        'expires_at',
        'completed_at',
        'cancelled_at',
    ];

    protected $casts = [
        'subtotal' => 'decimal:2',
        'shipping_cost' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'expires_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function checkout(): BelongsTo
    {
        return $this->belongsTo(Checkout::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
    public function stockReservations()
    {
        return $this->hasMany(StockReservation::class);
    }
    public function items()
    {
        return $this->hasMany(CheckoutGroupItem::class);
    }
}