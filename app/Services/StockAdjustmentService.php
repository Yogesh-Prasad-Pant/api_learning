<?php

namespace App\Services;

use App\Models\OrderItem;
use App\Models\ShopProduct;
use App\Models\StockAdjustment;
use Illuminate\Support\Facades\DB;

class StockAdjustmentService
{
    
    public function increase(
        OrderItem $item,
        int $quantity,
        string $reason,
        string $referenceKey,
        $actor = null
    ): StockAdjustment {
        if ($quantity < 1) {
            throw new \InvalidArgumentException('Adjustment quantity must be positive.');
        }

        return DB::transaction(function () use (
            $item, $quantity, $reason, $referenceKey, $actor
        ) {
            // Fast path for an adjustment that already exists.
            $existing = StockAdjustment::where('reference_key', $referenceKey)->first();

            if ($existing) {
                return $existing;
            }

            // Lock the inventory row before checking again.
            $product = ShopProduct::withTrashed()
                ->whereKey($item->shop_product_id)
                ->lockForUpdate()
                ->firstOrFail();

            // Another request may have created this adjustment while we waited.
            $existing = StockAdjustment::where('reference_key', $referenceKey)->first();

            if ($existing) {
                return $existing;
            }

            $before = (int) $product->stock;
            $after = $before + $quantity;

            $product->update([
                'stock' => $after,
                'is_available' => true,
            ]);

            return StockAdjustment::create([
                'shop_product_id' => $product->id,
                'order_id' => $item->order_id,
                'order_item_id' => $item->id,
                'type' => 'increase',
                'quantity' => $quantity,
                'stock_before' => $before,
                'stock_after' => $after,
                'reason' => $reason,
                'reference_key' => $referenceKey,
                'actor_type' => $actor ? get_class($actor) : null,
                'actor_id' => $actor?->getKey(),
                'metadata' => [
                    'order_number' => $item->order?->order_number,
                ],
            ]);
        }, 3);
    }
}