<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeliveryEvent extends Model
{
    protected $guarded = [];

    protected $casts = [
        'metadata' => 'array',
    ];

    public function delivery()
    {
        return $this->belongsTo(Delivery::class);
    }

    public function actor()
    {
        return $this->morphTo();
    }
}