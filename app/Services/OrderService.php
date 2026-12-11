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
use App\Models\Checkout;
use App\Models\CheckoutGroup;
use App\Models\StockReservation;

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
    public function placeCheckoutGroup($user, int $checkoutId, int $groupId): array
    {
        $result = DB::transaction(function () use ($user, $checkoutId, $groupId) {
            $checkout = Checkout::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->findOrFail($checkoutId);

            $group = CheckoutGroup::query()
                ->where('checkout_id', $checkout->id)
                ->lockForUpdate()
                ->findOrFail($groupId);

            // Make repeated requests safe: never create duplicate orders.
            if ($group->status === 'completed') {
                return [
                    'orders' => $group->orders()->with(['orderItems', 'shop.owner'])->get(),
                    'created' => false,
                ];
            }

            if (
                $group->status !== 'reserved' ||
                !$group->expires_at ||
                $group->expires_at->lte(now())
            ) {
                throw ValidationException::withMessages([
                    'checkout_group' => [
                        'This checkout group has no active reservation or its reservation has expired.',
                    ],
                ]);
            }

            $items = $group->items()
                ->with([
                    'shopProduct.product.category',
                    'shopProduct.shop.owner',
                ])
                ->orderBy('shop_product_id')
                ->get();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages([
                    'checkout_group' => ['This checkout group contains no items.'],
                ]);
            }

            // Aggregate quantities in case the same shop product appears more than once.
            $requiredQuantities = $items
                ->groupBy('shop_product_id')
                ->map(fn ($rows) => (int) $rows->sum('quantity'));

            // Lock inventory rows in a consistent order.
            $shopProducts = ShopProduct::query()
                ->with(['product.category', 'shop.owner'])
                ->whereIn('id', $requiredQuantities->keys())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($shopProducts->count() !== $requiredQuantities->count()) {
                throw ValidationException::withMessages([
                    'stock' => ['One or more products are no longer available.'],
                ]);
            }

            $now = now();

            // Lock and verify this group's active reservations.
            $reservations = StockReservation::query()
                ->where('checkout_group_id', $group->id)
                ->lockForUpdate()
                ->get();

            $groupReservedQuantities = $reservations
                ->where('status', 'active')
                ->filter(fn ($reservation) => $reservation->expires_at?->gt($now))
                ->groupBy('shop_product_id')
                ->map(fn ($rows) => (int) $rows->sum('quantity'));

            foreach ($requiredQuantities as $productId => $quantity) {
                if ((int) ($groupReservedQuantities[$productId] ?? 0) !== $quantity) {
                    throw ValidationException::withMessages([
                        'reservation' => [
                            'The stock reservation does not match the checkout items. Please prepare checkout again.',
                        ],
                    ]);
                }
            }

            // Ensure the total active reservations have not exceeded physical stock.
            $allActiveReservations = StockReservation::query()
                ->whereIn('shop_product_id', $requiredQuantities->keys())
                ->where('status', 'active')
                ->where('expires_at', '>', $now)
                ->selectRaw('shop_product_id, SUM(quantity) as reserved_quantity')
                ->groupBy('shop_product_id')
                ->pluck('reserved_quantity', 'shop_product_id');

            foreach ($requiredQuantities as $productId => $quantity) {
                $shopProduct = $shopProducts->get($productId);

                if (
                    !$shopProduct ||
                    !$shopProduct->product ||
                    !$shopProduct->shop ||
                    !$shopProduct->is_available ||
                    $shopProduct->stock < (int) ($allActiveReservations[$productId] ?? 0)
                ) {
                    throw ValidationException::withMessages([
                        'stock' => ['Reserved stock is no longer available.'],
                    ]);
                }

                $shop = $shopProduct->shop;

                if (
                    !$shop->canAcceptOrders() ||
                    !$shop->acceptsPaymentMethod($group->payment_method)
                ) {
                    throw ValidationException::withMessages([
                        'shop' => [
                            'A shop in this checkout group can no longer accept this order.',
                        ],
                    ]);
                }
            }

            // Revalidate the saved checkout price against the current product price.
            foreach ($items as $item) {
                $shopProduct = $shopProducts->get($item->shop_product_id);

                if (
                    round((float) $item->unit_price, 2) !==
                    round((float) $shopProduct->effective_price, 2)
                ) {
                    throw ValidationException::withMessages([
                        'price' => [
                            'A product price has changed. Please prepare checkout again.',
                        ],
                    ]);
                }
            }

            $createdOrders = [];

            // One order per shop, even when several shops share this payment group.
            $itemsByShop = $items->groupBy(
                fn ($item) => $shopProducts->get($item->shop_product_id)->shop_id
            );

            foreach ($itemsByShop as $shopId => $shopItems) {
                $subtotal = 0;
                $commissionAmount = 0;

                foreach ($shopItems as $item) {
                    $shopProduct = $shopProducts->get($item->shop_product_id);
                    $lineTotal = (float) $item->line_total;

                    $subtotal += $lineTotal;

                    $commissionRate =
                        $shopProduct->product->category->effective_commission ?? 0;

                    $commissionAmount += ($lineTotal * $commissionRate) / 100;
                }

                $shippingCost = 0;
                $discountAmount = 0;
                $totalPrice = $subtotal + $shippingCost - $discountAmount;

                $effectiveCommissionRate = $totalPrice > 0
                    ? ($commissionAmount / $totalPrice) * 100
                    : 0;

                $order = Order::create([
                    'checkout_group_id' => $group->id,
                    'shop_id' => $shopId,
                    'user_id' => $user->id,

                    'subtotal' => $subtotal,
                    'shipping_cost' => $shippingCost,
                    'discount_amount' => $discountAmount,
                    'total_price' => $totalPrice,

                    'commission_rate' => $effectiveCommissionRate,
                    'commission_amount' => $commissionAmount,
                    'vendor_earning' => $totalPrice - $commissionAmount,

                    'status' => 'pending',
                    'payment_status' => 'unpaid',
                    'payment_method' => $group->payment_method,

                    'customer_name' => $checkout->customer_name,
                    'customer_phone' => $checkout->customer_phone,
                    'shipping_address' => $checkout->shipping_address,
                    'billing_address' => $checkout->billing_address
                        ?? $checkout->shipping_address,
                    'customer_note' => $checkout->customer_note,
                ]);

                foreach ($shopItems as $item) {
                    $shopProduct = $shopProducts->get($item->shop_product_id);

                    $orderItem = $order->orderItems()->make([
                        'product_id' => $shopProduct->product_id,
                        'shop_product_id' => $shopProduct->id,
                        'product_name' => $shopProduct->product->name,
                        'quantity' => $item->quantity,
                        'unit_price' => $item->unit_price,
                        'total_item_price' => $item->line_total,
                        'attributes' => $item->attributes,
                    ]);

                    // Preserve SKU snapshots as the existing OrderService does.
                    $orderItem->shop_sku = $shopProduct->shop_sku;
                    $orderItem->global_sku = $shopProduct->product->sku;
                    $orderItem->save();
                }

                $createdOrders[] = $order;
            }

            // Deduct each reserved product quantity exactly once.
            foreach ($requiredQuantities as $productId => $quantity) {
                $shopProduct = $shopProducts->get($productId);
                $newStock = $shopProduct->stock - $quantity;

                $shopProduct->update([
                    'stock' => $newStock,
                    'is_available' => $newStock > 0,
                ]);
            }

            // Convert this group's reservations; they must no longer count as active.
            StockReservation::query()
                ->where('checkout_group_id', $group->id)
                ->where('status', 'active')
                ->update([
                    'status' => 'converted',
                    'converted_at' => $now,
                ]);

            $group->update([
                'status' => 'completed',
                'completed_at' => $now,
            ]);

            // Collect every original cart item linked to this checkout,
            // including items in groups that will be cancelled or have expired.
            $allCartItemIds = $checkout->groups()
                ->with('items:id,checkout_group_id,cart_item_id')
                ->get()
                ->flatMap(fn ($checkoutGroup) => $checkoutGroup->items->pluck('cart_item_id'))
                ->filter()
                ->unique();

            // Cancel all other unfinished groups after this group succeeds.
            $otherGroups = $checkout->groups()
                ->where('id', '!=', $group->id)
                ->whereIn('status', ['pending', 'reserved'])
                ->lockForUpdate()
                ->get();

            $otherGroupIds = $otherGroups->pluck('id');

            if ($otherGroupIds->isNotEmpty()) {
                // Release active reservations belonging to the other groups.
                StockReservation::query()
                    ->whereIn('checkout_group_id', $otherGroupIds)
                    ->where('status', 'active')
                    ->update([
                        'status' => 'released',
                        'released_at' => $now,
                        'updated_at' => $now,
                    ]);

                // Keep the group records, but mark them cancelled.
                CheckoutGroup::query()
                    ->whereIn('id', $otherGroupIds)
                    ->update([
                        'status' => 'cancelled',
                        'cancelled_at' => $now,
                        'updated_at' => $now,
                    ]);
            }

            // One successfully placed group completes the main checkout.
            $checkout->update([
                'status' => 'completed',
                'completed_at' => $now,
            ]);

            // Remove all original cart rows belonging to this checkout.
            $cart = Cart::query()
                ->where('user_id', $user->id)
                ->first();

            if ($cart && $allCartItemIds->isNotEmpty()) {
                $cart->items()
                    ->whereIn('id', $allCartItemIds)
                    ->delete();
            }
            return [
                'orders' => Order::query()
                    ->whereIn('id', collect($createdOrders)->pluck('id'))
                    ->with(['orderItems', 'shop.owner'])
                    ->get(),
                'created' => true,
            ];
        }, 3);

        // Notifications are sent only after the transaction commits.
        if ($result['created']) {
            foreach ($result['orders'] as $order) {
                $user->notify(new OrderPlacedNotification($order));

                if ($order->shop?->owner) {
                    $order->shop->owner->notify(
                        new AdminNewOrderNotification($order)
                    );
                }
            }
        }

        return $result['orders']->all();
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