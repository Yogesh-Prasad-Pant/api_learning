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
        'attributes',
    ];


    protected $casts = [
        'quantity' => 'integer',
        'accepted_quantity' => 'integer',
        'rejected_quantity' => 'integer',
        'unit_price' => 'decimal:2',
        'total_item_price' => 'decimal:2',
        'attributes' => 'array',
    ];
    public function order(){
        return $this->belongsTo(Order::class);
    }
    public function product(){
        return $this->belongsTo(Product::class);
    }
    //
}
