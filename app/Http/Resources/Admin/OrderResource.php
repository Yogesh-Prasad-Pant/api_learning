<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'shop_id' => $this->shop_id,
            'user_id' => $this->user_id,

            'status' => $this->status,
            'fulfillment_status' => $this->fulfillment_status,
            'payment_status' => $this->payment_status,
            'payment_method' => $this->payment_method,

            'subtotal' => (float) $this->subtotal,
            'delivery_charge' => (float) $this->delivery_charge,
            'discount_amount' => (float) $this->discount_amount,
            'total_price' => (float) $this->total_price,
            'cod_collectible_amount' => (float) ($this->cod_collectible_amount ?? 0),

            'tracking_number' => $this->tracking_number,
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'fulfillment_completed_at' => $this->fulfillment_completed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),

            'user' => $this->whenLoaded('user', fn () => [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'email' => $this->user->email,
                'phone' => $this->user->phone,
            ]),

            'shop' => $this->whenLoaded('shop', fn () => [
                'id' => $this->shop->id,
                'shop_name' => $this->shop->shop_name,
            ]),

            'order_items' => $this->whenLoaded('orderItems'),
            'delivery' => $this->whenLoaded('delivery'),
            'returns' => $this->whenLoaded('returns'),
        ];
    }
}