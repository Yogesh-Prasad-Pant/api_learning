<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentRefund extends Model
{
    protected $fillable = [
        'payment_id',
        'order_id',
        'amount',
        'reason',
        'recipient',
        'destination',
        'gateway_reference',
        'status',
        'gateway_response',
        'requested_at',
        'processed_at',
        'completed_at',
        'order_item_id',
        'responsibility',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'gateway_response' => 'array',
        'requested_at' => 'datetime',
        'processed_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}
