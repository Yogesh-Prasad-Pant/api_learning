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
use App\Models\Payment;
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
                
            $latestPayment = Payment::query()
                ->where('checkout_group_id', $group->id)
                ->orderByDesc('id')
                ->first();

            if ($latestPayment?->status === 'reconciliation_required') {
                throw ValidationException::withMessages([
                    'payment' => [
                        'The previous payment attempt requires reconciliation before order placement can continue.',
                    ],
                ]);
            }

            // Idempotency: do not create duplicate orders.
            if (in_array($group->status, ['completed', 'pending_payment'], true)) {
                return [
                    'orders' => $group->orders()
                        ->with(['orderItems', 'shop.owner'])
                        ->get(),
                    'created' => false,
                    'notify' => false,
                ];
            }

            if ($group->status !== 'reserved' || !$group->expires_at || $group->expires_at->lte(now())) {
                throw ValidationException::withMessages([
                    'checkout_group' => [
                        'This checkout group has no active reservation or its reservation has expired.',
                    ],
                ]);
            }

            $items = $group->items()
                ->with(['shopProduct.product.category', 'shopProduct.shop.owner'])
                ->orderBy('shop_product_id')
                ->get();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages([
                    'checkout_group' => ['This checkout group contains no items.'],
                ]);
            }

            $requiredQuantities = $items
                ->groupBy('shop_product_id')
                ->map(fn ($rows) => (int) $rows->sum('quantity'));
            $now = now();

            $reservations = StockReservation::query()
                ->where('checkout_group_id', $group->id)
                ->lockForUpdate()
                ->get();
                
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

                if (
                    !$shopProduct->shop->canAcceptOrders() ||
                    !$shopProduct->shop->supportsCheckoutGroup($group->payment_method)
                ) {
                    throw ValidationException::withMessages([
                        'shop' => [
                            'A shop in this checkout group can no longer accept this order.',
                        ],
                    ]);
                }
            }

            // Revalidate prices before creating orders.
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

            // Reuse existing orders when an expired checkout group is reserved again.
            // Never create a second set of orders for the same checkout group.
            $existingOrders = $group->orders()
                ->with(['orderItems', 'shop.owner'])
                ->orderBy('id')
                ->get();

            if ($existingOrders->isNotEmpty()) {
                // Existing orders must still be unpaid and awaiting fulfilment.
                if ($existingOrders->contains(fn ($order) =>
                    $order->payment_status !== 'unpaid' ||
                    $order->status !== 'pending' ||
                    $order->payment_method !== $group->payment_method
                )) {
                    throw ValidationException::withMessages([
                        'orders' => [
                            'Existing orders cannot be reused because their status has changed.',
                        ],
                    ]);
                }

                // Verify that existing order quantities still match checkout items.
                $existingQuantities = $existingOrders
                    ->flatMap(fn ($order) => $order->orderItems)
                    ->groupBy('shop_product_id')
                    ->map(fn ($rows) => (int) $rows->sum('quantity'));

                if ($existingQuantities->count() !== $requiredQuantities->count()) {
                    throw ValidationException::withMessages([
                        'orders' => [
                            'Existing orders do not match the checkout items.',
                        ],
                    ]);
                }

                foreach ($requiredQuantities as $productId => $quantity) {
                    if (
                        (int) ($existingQuantities[$productId] ?? 0)
                        !== (int) $quantity
                    ) {
                        throw ValidationException::withMessages([
                            'orders' => [
                                'Existing order quantities do not match the checkout.',
                            ],
                        ]);
                    }
                }

                // Verify that the same shops are represented.
                $expectedShopIds = $items
                    ->map(fn ($item) => (int) $shopProducts->get($item->shop_product_id)->shop_id)
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                $existingShopIds = $existingOrders
                    ->pluck('shop_id')
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                if (
                    count($existingOrders) !== count($expectedShopIds) ||
                    $existingShopIds !== $expectedShopIds
                ) {
                    throw ValidationException::withMessages([
                        'orders' => [
                            'Existing orders do not match the checkout shops.',
                        ],
                    ]);
                }

                // Confirm the order total still matches the checkout group.
                if (
                    round((float) $existingOrders->sum('total_price'), 2) !==
                    round((float) $group->total_amount, 2)
                ) {
                    throw ValidationException::withMessages([
                        'orders' => [
                            'Existing order totals do not match the checkout group.',
                        ],
                    ]);
                }

                // Reuse the original orders and continue with payment.
                $group->update([
                    'status' => 'pending_payment',
                ]);

                return [
                    'orders' => $existingOrders,
                    'created' => false,
                    'notify' => false,
                ];
            }

            $createdOrders = [];

            // Create one independent order for each shop.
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

                    $commissionAmount += round(
                        ($lineTotal * $commissionRate) / 100,
                        2
                    );
                }

                $deliveryCharge = 0.00;
                $discountAmount = 0.00;
                $totalPrice = $subtotal + $deliveryCharge - $discountAmount;

                $effectiveCommissionRate = $totalPrice > 0
                    ? ($commissionAmount / $totalPrice) * 100
                    : 0;

                $order = Order::create([
                    'checkout_group_id' => $group->id,
                    'shop_id' => $shopId,
                    'user_id' => $user->id,
                    'subtotal' => $subtotal,
                    'delivery_charge' => $deliveryCharge,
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

                    $commissionRate = (float) (
                        $shopProduct->product->category->effective_commission ?? 0
                    );

                    $lineCommission = round(
                        ((float) $item->line_total * $commissionRate) / 100,
                        2
                    );

                    $orderItem = $order->orderItems()->make([
                        'product_id' => $shopProduct->product_id,
                        'shop_product_id' => $shopProduct->id,
                        'product_name' => $shopProduct->product->name,
                        'quantity' => $item->quantity,
                        'accepted_quantity' => 0,
                        'rejected_quantity' => 0,
                        'status' => 'pending',
                        'unit_price' => $item->unit_price,
                        'total_item_price' => $item->line_total,
                        'commission_rate' => $commissionRate,
                        'commission_amount' => $lineCommission,
                        'attributes' => $item->attributes,
                    ]);

                    $orderItem->shop_sku = $shopProduct->shop_sku;
                    $orderItem->global_sku = $shopProduct->product->sku;
                    $orderItem->save();
                }

                $createdOrders[] = $order;
            }

            $isCod = $group->payment_method === 'cod';

            if ($isCod) {
                // COD is confirmed immediately: deduct stock and convert reservations.
                foreach ($requiredQuantities as $productId => $quantity) {
                    $shopProduct = $shopProducts->get($productId);
                    $newStock = $shopProduct->stock - $quantity;

                    $shopProduct->update([
                        'stock' => $newStock,
                        'is_available' => $newStock > 0,
                    ]);
                }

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
            } else {
                // Online orders remain unpaid and reserved until gateway verification.
                $group->update([
                    'status' => 'pending_payment',
                ]);
            }

            // Recalculate the overall checkout status.
            $groupStatuses = $checkout->groups()->pluck('status');

            if ($groupStatuses->every(fn ($status) => $status === 'completed')) {
                $checkout->update([
                    'status' => 'completed',
                    'completed_at' => $checkout->completed_at ?? now(),
                ]);
            } elseif ($groupStatuses->contains('completed')) {
                $checkout->update([
                    'status' => 'partially_completed',
                ]);
            } elseif ($groupStatuses->contains(fn ($status) =>
                in_array($status, ['reserved', 'pending_payment'], true)
            )) {
                $checkout->update([
                    'status' => 'reserved',
                ]);
            } elseif ($groupStatuses->every(fn ($status) =>
                in_array($status, ['expired', 'cancelled'], true)
            )) {
                $checkout->update([
                    'status' => 'draft',
                ]);
            }

            // Remove only cart items belonging to this payment group.
            $cartItemIds = $items->pluck('cart_item_id')->filter()->unique();

            if ($cartItemIds->isNotEmpty()) {
                $cart = Cart::query()
                    ->where('user_id', $user->id)
                    ->first();

                if ($cart) {
                    $cart->items()
                        ->whereIn('id', $cartItemIds)
                        ->delete();
                }
            }

            return [
                'orders' => Order::query()
                    ->whereIn('id', collect($createdOrders)->pluck('id'))
                    ->with(['orderItems', 'shop.owner'])
                    ->get(),
                'created' => true,
                'notify' => $isCod,
            ];
        }, 3);

        // Notify only after the transaction commits.
        // Online orders are notified after successful payment verification.
        if ($result['created'] && $result['notify']) {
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