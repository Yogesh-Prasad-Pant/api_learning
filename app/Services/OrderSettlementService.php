<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Shop;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class OrderSettlementService
{
    public function settleOrder(Order $order): void
    {
        DB::transaction(function () use ($order) {
            $lockedOrder = Order::whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $lockedOrder->is_credited ||
                $lockedOrder->status !== 'delivered' ||
                $lockedOrder->payment_status !== 'paid'
            ) {
                return;
            }

            $shop = Shop::whereKey($lockedOrder->shop_id)
                ->lockForUpdate()
                ->first();

            if (!$shop) {
                throw ValidationException::withMessages([
                    'shop' => ['The shop for this order was not found.'],
                ]);
            }

            $earning = max(0, (float) $lockedOrder->vendor_earning);

            $shop->increment('balance', $earning);

            if (Schema::hasColumn('shops', 'total_earnings')) {
                $shop->increment('total_earnings', $earning);
            }

            $lockedOrder->update([
                'is_credited' => true,
            ]);
        }, 3);
    }

    /**
     * Reverse the vendor's share for a shop-responsible customer return.
     * Inventory restoration is handled separately by StockAdjustmentService.
     */
    public function reverseVendorEarningForReturn(
        Order $order,
        OrderItem $item,
        int $quantity
    ): void {
        if ($quantity < 1) {
            return;
        }

        DB::transaction(function () use ($order, $item, $quantity) {
            $lockedOrder = Order::whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            $amount = round(
                (float) $item->unit_price * $quantity,
                2
            );

            $rate = (float) $item->commission_rate;

            if ($rate <= 0) {
                $rate = (float) $lockedOrder->commission_rate;
            }

            $commission = round($amount * $rate / 100, 2);
            $vendorShare = max(0, $amount - $commission);

            if ($lockedOrder->is_credited) {
                $shop = Shop::whereKey($lockedOrder->shop_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $shop->decrement('balance', $vendorShare);

                if (Schema::hasColumn('shops', 'total_earnings')) {
                    $shop->decrement('total_earnings', $vendorShare);
                }
            }

            $lockedOrder->update([
                'commission_amount' => max(
                    0,
                    round((float) $lockedOrder->commission_amount - $commission, 2)
                ),
                'vendor_earning' => max(
                    0,
                    round((float) $lockedOrder->vendor_earning - $vendorShare, 2)
                ),
            ]);
        }, 3);
    }

    /**
     * Full financial reversal only.
     * Never restore inventory here; inspected returns own inventory restoration.
     */
    public function refundOrder(Order $order): void
    {
        DB::transaction(function () use ($order) {
            $lockedOrder = Order::whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOrder->is_credited) {
                $shop = Shop::whereKey($lockedOrder->shop_id)
                    ->lockForUpdate()
                    ->first();

                if ($shop) {
                    $earning = max(
                        0,
                        (float) $lockedOrder->vendor_earning
                    );

                    $shop->decrement('balance', $earning);

                    if (Schema::hasColumn('shops', 'total_earnings')) {
                        $shop->decrement('total_earnings', $earning);
                    }
                }
            }

            $lockedOrder->update([
                'is_credited' => false,
                'status' => 'returned',
                'payment_status' => 'refunded',
                'returned_at' => now(),
            ]);
        }, 3);
    }
}