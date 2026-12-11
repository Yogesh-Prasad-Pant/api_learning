<?php

namespace App\Services;

use App\Models\CheckoutGroup;
use App\Models\ShopProduct;
use App\Models\StockReservation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CheckoutReservationService
{
    private const RESERVATION_MINUTES = 10;
    private const ATTEMPT_WINDOW_MINUTES = 30;
    private const MAX_ATTEMPTS = 2;

    public function reserve(User $user, int $groupId): CheckoutGroup
    {
        return DB::transaction(function () use ($user, $groupId) {
            $now = now();

            $this->expireDue();

            $group = CheckoutGroup::query()
                ->whereKey($groupId)
                ->whereHas('checkout', fn ($q) =>
                    $q->where('user_id', $user->id)
                )
                ->lockForUpdate()
                ->firstOrFail();

            // A repeated request must not extend the reservation.
            if (
                $group->status === 'reserved' &&
                $group->expires_at &&
                $group->expires_at->isFuture()
            ) {
                return $group->load('stockReservations');
            }

            if ($group->status !== 'pending') {
                throw ValidationException::withMessages([
                    'checkout_group' => [
                        'This checkout group can no longer be reserved. Create a new checkout.',
                    ],
                ]);
            }

            // Never allow a released or expired group to reserve again.
            if ($group->stockReservations()->exists()) {
                throw ValidationException::withMessages([
                    'checkout_group' => [
                        'This checkout group has already had a reservation attempt. Create a new checkout.',
                    ],
                ]);
            }

            $group->load([
                'items.shopProduct.shop.owner',
                'items.shopProduct.product.category',
            ]);

            if ($group->items->isEmpty()) {
                throw ValidationException::withMessages([
                    'checkout_group' => ['This checkout group has no items.'],
                ]);
            }

            // Validate shops, payment methods and saved prices.
            foreach ($group->items as $item) {
                $product = $item->shopProduct;
                $shop = $product?->shop;

                if (!$product || !$shop || !$product->product) {
                    throw ValidationException::withMessages([
                        'items' => ['A product in this checkout is no longer available.'],
                    ]);
                }

                if (!$shop->canAcceptOrders()) {
                    throw ValidationException::withMessages([
                        'shop' => ["{$shop->shop_name} cannot currently accept orders."],
                    ]);
                }

                if (!$shop->acceptsPaymentMethod($group->payment_method)) {
                    throw ValidationException::withMessages([
                        'payment_method' => [
                            "{$shop->shop_name} no longer accepts this payment method.",
                        ],
                    ]);
                }

                if (!$product->is_available) {
                    throw ValidationException::withMessages([
                        'stock' => ["{$product->product->name} is unavailable."],
                    ]);
                }

                if (
                    round((float) $item->unit_price, 2) !==
                    round((float) $product->effective_price, 2)
                ) {
                    throw ValidationException::withMessages([
                        'price' => [
                            "The price of {$product->product->name} has changed. Please create a new checkout.",
                        ],
                    ]);
                }
            }

            // Combine different cart lines for the same shop product.
            $quantities = $group->items
                ->groupBy('shop_product_id')
                ->map(fn ($items) => (int) $items->sum('quantity'));

            $productIds = $quantities->keys()->sort()->values();

            // Lock product rows in a consistent order to prevent overselling.
            $products = ShopProduct::query()
                ->whereIn('id', $productIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($products->count() !== $productIds->count()) {
                throw ValidationException::withMessages([
                    'stock' => ['One or more products no longer exist.'],
                ]);
            }

            // Count active reservations belonging to all customers.
            $reservedQuantities = StockReservation::query()
                ->whereIn('shop_product_id', $productIds)
                ->where('status', 'active')
                ->where('expires_at', '>', $now)
                ->selectRaw('shop_product_id, SUM(quantity) as reserved_quantity')
                ->groupBy('shop_product_id')
                ->pluck('reserved_quantity', 'shop_product_id');

            // Load this customer's recent reservation attempts.
            $recentAttempts = StockReservation::query()
                ->whereIn('shop_product_id', $productIds)
                ->whereHas('checkoutGroup.checkout', fn ($q) =>
                    $q->where('user_id', $user->id)
                )
                ->where('created_at', '>=', $now->copy()->subMinutes(
                    self::ATTEMPT_WINDOW_MINUTES
                ))
                ->get()
                ->groupBy('shop_product_id');

            foreach ($quantities as $productId => $requiredQuantity) {
                $product = $products->get($productId);

                $attempts = $recentAttempts->get($productId, collect());

                if ($attempts->count() >= self::MAX_ATTEMPTS) {
                    throw ValidationException::withMessages([
                        'reservation' => [
                            'You have reached the reservation attempt limit for a product. Please try again later.',
                        ],
                    ]);
                }

                $hasActiveOwnReservation = $attempts->contains(
                    fn ($reservation) =>
                        $reservation->status === 'active' &&
                        $reservation->expires_at->isFuture()
                );

                if ($hasActiveOwnReservation) {
                    throw ValidationException::withMessages([
                        'reservation' => [
                            'You already have an active reservation for this product.',
                        ],
                    ]);
                }

                $alreadyReserved = (int) ($reservedQuantities[$productId] ?? 0);
                $availableStock = (int) $product->stock - $alreadyReserved;

                if ($requiredQuantity > $availableStock) {
                    throw ValidationException::withMessages([
                        'stock' => [
                            "Insufficient available stock for {$product->product->name}.",
                        ],
                    ]);
                }
            }

            $expiresAt = $now->copy()->addMinutes(
                self::RESERVATION_MINUTES
            );

            foreach ($quantities as $productId => $quantity) {
                $group->stockReservations()->create([
                    'shop_product_id' => $productId,
                    'quantity' => $quantity,
                    'status' => 'active',
                    'expires_at' => $expiresAt,
                ]);
            }

            $group->update([
                'status' => 'reserved',
                'expires_at' => $expiresAt,
            ]);

            return $group->fresh('stockReservations');
        }, 3);
    }

    public function release(User $user, int $groupId): CheckoutGroup
    {
        return DB::transaction(function () use ($user, $groupId) {
            $group = CheckoutGroup::query()
                ->whereKey($groupId)
                ->whereHas('checkout', fn ($q) =>
                    $q->where('user_id', $user->id)
                )
                ->lockForUpdate()
                ->firstOrFail();

            if ($group->status === 'completed') {
                throw ValidationException::withMessages([
                    'checkout_group' => [
                        'A completed checkout group cannot be released.',
                    ],
                ]);
            }

            if ($group->status === 'cancelled') {
                return $group->load('stockReservations');
            }

            $group->stockReservations()
                ->where('status', 'active')
                ->update([
                    'status' => 'released',
                    'released_at' => now(),
                    'updated_at' => now(),
                ]);

            $group->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
            ]);

            return $group->fresh('stockReservations');
        }, 3);
    }

    public function expireDue(): void
    {
        $now = now();

        StockReservation::query()
            ->where('status', 'active')
            ->where('expires_at', '<=', $now)
            ->update([
                'status' => 'expired',
                'released_at' => $now,
                'updated_at' => $now,
            ]);

        CheckoutGroup::query()
            ->where('status', 'reserved')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now)
            ->update([
                'status' => 'expired',
                'updated_at' => $now,
            ]);
    }
}
