<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderReturnPhoto extends Model
{
    protected $guarded = [];

    public function orderReturn()
    {
        return $this->belongsTo(OrderReturn::class);
    }

    public function orderReturnItem()
    {
        return $this->belongsTo(OrderReturnItem::class);
    }

    public function uploadedByUser()
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }
}