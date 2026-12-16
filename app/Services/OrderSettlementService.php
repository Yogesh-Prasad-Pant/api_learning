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
    /**
     * Credit vendor earnings once, after delivery and payment confirmation.
     */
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
                ->firstOrFail();

            $earning = max(
                0,
                round((float) $lockedOrder->vendor_earning, 2)
            );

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
     * Reverse vendor earnings for returned or undelivered quantities.
     *
     * The reference key must uniquely identify the return item.
     */
    public function reverseVendorEarningForReturn(
        Order $order,
        OrderItem $item,
        int $quantity,
        string $referenceKey,
        string $responsibility,
        string $reason
    ): void {
        if ($quantity < 1) {
            return;
        }

        DB::transaction(function () use (
            $order,
            $item,
            $quantity,
            $referenceKey,
            $responsibility,
            $reason
        ) {
            $lockedOrder = Order::whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedItem = OrderItem::whereKey($item->id)
                ->where('order_id', $lockedOrder->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                DB::table('order_financial_adjustments')
                    ->where('reference_key', $referenceKey)
                    ->exists()
            ) {
                return;
            }

            if ($quantity > (int) $lockedItem->quantity) {
                throw ValidationException::withMessages([
                    'quantity' => [
                        'Adjustment quantity exceeds the original order quantity.',
                    ],
                ]);
            }

            $amount = round(
                (float) $lockedItem->unit_price * $quantity,
                2
            );

            $rate = (float) $lockedItem->commission_rate;

            if ($rate <= 0) {
                $rate = (float) $lockedOrder->commission_rate;
            }

            $commissionReduction = round(
                $amount * $rate / 100,
                2
            );

            $vendorReduction = max(
                0,
                round($amount - $commissionReduction, 2)
            );

            DB::table('order_financial_adjustments')->insert([
                'order_id' => $lockedOrder->id,
                'order_item_id' => $lockedItem->id,
                'reference_key' => $referenceKey,
                'quantity' => $quantity,
                'amount' => $amount,
                'commission_reduction' => $commissionReduction,
                'vendor_reduction' => $vendorReduction,
                'cod_reduction' => 0,
                'responsibility' => $responsibility,
                'reason' => $reason,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // If earnings were already credited, reverse the vendor balance.
            if ($lockedOrder->is_credited) {
                $shop = Shop::whereKey($lockedOrder->shop_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $shop->decrement('balance', $vendorReduction);

                if (Schema::hasColumn('shops', 'total_earnings')) {
                    $shop->decrement(
                        'total_earnings',
                        $vendorReduction
                    );
                }
            }

            $lockedOrder->update([
                'commission_amount' => max(
                    0,
                    round(
                        (float) $lockedOrder->commission_amount
                        - $commissionReduction,
                        2
                    )
                ),

                'vendor_earning' => max(
                    0,
                    round(
                        (float) $lockedOrder->vendor_earning
                        - $vendorReduction,
                        2
                    )
                ),
            ]);
        }, 3);
    }


    /**
     * Full vendor settlement reversal.
     *
     * This method does not restore stock or create gateway refunds.
     */
    public function refundOrder(Order $order): void
    {
        DB::transaction(function () use ($order) {
            $lockedOrder = Order::whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                !$lockedOrder->is_credited &&
                $lockedOrder->payment_status === 'refunded'
            ) {
                return;
            }

            if ($lockedOrder->is_credited) {
                $shop = Shop::whereKey($lockedOrder->shop_id)
                    ->lockForUpdate()
                    ->first();

                if ($shop) {
                    $earning = max(
                        0,
                        round((float) $lockedOrder->vendor_earning, 2)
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
