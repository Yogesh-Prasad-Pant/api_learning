<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\Order;
use App\Models\Shop;
use App\Models\ShopProduct;
use App\Notifications\AdminNewOrderNotification;
use App\Notifications\OrderPlacedNotification;
use App\Notifications\OrderStatusUpdatedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderService
{
    /**
     * Handle the checkout flow and split cart items by vendor/shop.
     *
     * @param  \App\Models\User  $user
     * @param  array  $validatedData
     * @return array
     *
     * @throws ValidationException
     */
    public function checkout($user, array $validatedData): array
    {
        // 1. Execute DB Transaction (Creates orders & clears cart)
        $createdOrders = DB::transaction(function () use ($user, $validatedData) {
            $cart = Cart::with(['items.shopProduct.product.category'])
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if (! $cart || $cart->items->isEmpty()) {
                throw ValidationException::withMessages([
                    'cart' => ['Your cart is empty or no longer available.'],
                ]);
            }

            // Group items by shop_id for multi-vendor splitting
            $groupedItems = $cart->items->groupBy('shop_id');
            
            // Bulk validate all shops exist in 1 query
            $shops = Shop::whereIn('id', $groupedItems->keys())
                ->get()
                ->keyBy('id');

            $orders = [];

            foreach ($groupedItems as $shopId => $items) {
                if (! $shops->has($shopId)) {
                    throw ValidationException::withMessages([
                        'shop' => ["Shop ID {$shopId} no longer exists."],
                    ]);
                }

                $shop = $shops->get($shopId);

                if (! $shop->canAcceptOrders()) {
                    throw ValidationException::withMessages([
                        'shop' => ["{$shop->shop_name} is currently not accepting orders."],
                    ]);
                }

                $subtotal = 0;
                $totalCommissionAmount = 0;
                $orderItemsData = [];
                $itemsToCreate = [];

                // Eager lock all required shop products + eager load relations to prevent N+1
                $productIds = $items->pluck('shop_product_id');
                $shopProducts = ShopProduct::with(['product.category'])
                    ->whereIn('id', $productIds)
                    ->where('shop_id', $shopId)
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                // Verify availability & calculate pricing
                foreach ($items as $item) {
                    /** @var ShopProduct|null $shopProduct */
                    $shopProduct = $shopProducts->get($item->shop_product_id);

                    if (! $shopProduct || ! $shopProduct->is_available || $shopProduct->stock < $item->quantity) {
                        $productName = $shopProduct->product->name ?? 'Product';
                        throw ValidationException::withMessages([
                            'stock' => ["Item '{$productName}' is out of stock or unavailable."],
                        ]);
                    }

                    $unitPrice = $shopProduct->effective_price;
                    $itemTotal = $unitPrice * $item->quantity;
                    $subtotal += $itemTotal;

                    $itemCommissionRate = $shopProduct->product->category->effective_commission ?? 0.00;
                    $itemCommissionAmount = ($itemTotal * $itemCommissionRate) / 100;
                    $totalCommissionAmount += $itemCommissionAmount;

                    $orderItemsData[] = [
                        'shop_product' => $shopProduct,
                        'quantity'     => $item->quantity,
                    ];
                    $itemsToCreate[] = [
                        'product_id'       => $shopProduct->product_id,
                        'shop_product_id'  => $shopProduct->id,
                        'product_name'     => $shopProduct->product->name ?? 'Product',
                        'shop_sku'         => $shopProduct->shop_sku,
                        'global_sku'       => $shopProduct->product->sku,
                        'quantity'         => $item->quantity,
                        'unit_price'       => $unitPrice,
                        'total_item_price' => $itemTotal,
                        'attributes'       => $item->attributes,
                    ];
                }

                $shippingCost = 0.00;
                $discountAmount = 0.00;
                $totalPrice = $subtotal + $shippingCost - $discountAmount;

                $effectiveOrderCommissionRate = $totalPrice > 0 ? ($totalCommissionAmount / $totalPrice) * 100 : 0.00;
                $vendorEarning = $totalPrice - $totalCommissionAmount;

                $shippingAddress = $validatedData['shipping_address'];
                $billingAddress = $validatedData['billing_address'] ?? $validatedData['shipping_address'];

                // Create Order record for this specific vendor
                $order = Order::create([
                    'shop_id'           => $shopId,
                    'user_id'           => $user->id,
                    'subtotal'          => $subtotal,
                    'shipping_cost'     => $shippingCost,
                    'discount_amount'   => $discountAmount,
                    'total_price'       => $totalPrice,
                    'commission_rate'   => $effectiveOrderCommissionRate,
                    'commission_amount' => $totalCommissionAmount,
                    'vendor_earning'    => $vendorEarning,
                    'status'            => 'pending',
                    'payment_status'    => 'unpaid',
                    'payment_method'    => $validatedData['payment_method'],
                    'customer_name'     => $validatedData['customer_name'],
                    'customer_phone'    => $validatedData['customer_phone'],
                    'shipping_address'  => $shippingAddress,
                    'billing_address'   => $billingAddress,
                    'customer_note'     => $validatedData['customer_note'] ?? null,
                ]);

                // Create OrderItems in batch via relation (preserves Eloquent $casts)
                foreach ($itemsToCreate as $itemData) {
                    $orderItem = $order->orderItems()->make([
                        'product_id'       => $itemData['product_id'],
                        'shop_product_id'  => $itemData['shop_product_id'],
                        'product_name'     => $itemData['product_name'],
                        'quantity'         => $itemData['quantity'],
                        'unit_price'       => $itemData['unit_price'],
                        'total_item_price' => $itemData['total_item_price'],
                        'attributes'       => $itemData['attributes'],
                    ]);
                    // Assign SKU snapshots explicitly.
                    $orderItem->shop_sku = $itemData['shop_sku'];
                    $orderItem->global_sku = $itemData['global_sku'];

                    $orderItem->save();
                }

                // Update inventory stock for each product
                foreach ($orderItemsData as $itemData) {
                    /** @var ShopProduct $shopProduct */
                    $shopProduct = $itemData['shop_product'];
                    $newStock = $shopProduct->stock - $itemData['quantity'];

                    $shopProduct->update([
                        'stock'        => max(0, $newStock),
                        'is_available' => $newStock > 0,
                    ]);
                }

                // Eager load relations for the return payload
                $orders[] = $order->load(['orderItems', 'shop.owner']);
            }

            // Clear cart items after successful order creation
            $cart->items()->delete();

            return $orders;
        });

        // 2. Dispatch Notifications AFTER DB transaction commits safely
        foreach ($createdOrders as $order) {
            $user->notify(new OrderPlacedNotification($order));

            if ($order->shop && $order->shop->owner) {
                $order->shop->owner->notify(new AdminNewOrderNotification($order));
            }
        }

        return $createdOrders;
    }

    /**
     * Cancel an existing order if unpaid (if order in cod mode) and restore inventory stock.
     */
    public function cancelOrder(Order $order, string $reason): Order
    {
        $cancelledOrder = DB::transaction(function () use ($order, $reason) {
            $order->loadMissing('orderItems');
            $order->update([
                'status'              => 'cancelled',
                'cancel_status'       => 'approved',
                'cancel_reason'       => $reason,
                'cancel_requested_at' => now(),
                'cancelled_at'        => now(),
            ]);
            $shopProductIds = $order->orderItems
                ->pluck('shop_product_id')
                ->filter();

            $shopProducts = ShopProduct::where('shop_id', $order->shop_id)
                ->whereIn('id', $shopProductIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($order->orderItems as $item) {
                if ($item->shop_product_id && $shopProduct = $shopProducts->get($item->shop_product_id)) {
                    $shopProduct->update([
                        'stock'        => $shopProduct->stock + $item->quantity,
                        'is_available' => true,
                    ]);
                }
            }
            return $order->fresh(['orderItems', 'shop.owner']);
        });
        if ($cancelledOrder->shop && $cancelledOrder->shop->owner) {
            $cancelledOrder->shop->owner->notify(new OrderStatusUpdatedNotification($cancelledOrder));
        }
        return $cancelledOrder;
    }
}