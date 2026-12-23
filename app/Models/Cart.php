<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Cart extends Model
{
    use HasFactory;
    protected $fillable = [
        'user_id',
        'session_id',
    ];
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function items()
    {
        return $this->hasMany(CartItem::class);
    }
    public function getTotalPriceAttribute(): float
    {
        return (float) $this->items->sum(function ($item) {
            if (!$item->shopProduct) {
                return 0;
            }

            return $item->quantity * $item->shopProduct->effective_price;
        });
    }

    //
}
