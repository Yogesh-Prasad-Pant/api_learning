<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderReturn extends Model
{
    protected $guarded = [];

    protected $casts = [
        'shop_responded_at' => 'datetime',
        'decided_at' => 'datetime',
        'collected_at' => 'datetime',
        'inspected_at' => 'datetime',
        'refund_amount' => 'decimal:2',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function customer()
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function items()
    {
        return $this->hasMany(OrderReturnItem::class);
    }

    public function photos()
    {
        return $this->hasMany(OrderReturnPhoto::class);
    }

    public function decidedByAdmin()
    {
        return $this->belongsTo(Admin::class, 'decided_by_admin_id');
    }
}