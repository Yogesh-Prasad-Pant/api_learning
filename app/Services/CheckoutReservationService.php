<?php

namespace App\Services;

use App\Models\Checkout;
use App\Models\CheckoutGroup;
use App\Models\ShopProduct;
use App\Models\StockReservation;
use App\Models\User;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;


class CheckoutReservationService
{
    private const RESERVATION_MINUTES = 10;
    private const ATTEMPT_WINDOW_MINUTES = 30;
    private const MAX_ATTEMPTS = 2;

    /**
     * Reserve stock for every payment group in a checkout atomically.
     */
    
    public function reserveCheckout(User $user, int $checkoutId): Checkout
    {
        // Expire old reservations before starting a new reservation attempt.
        $this->expireDue();

        return DB::transaction(function () use ($user, $checkoutId) {
            $now = now();

            // Lock the checkout first so two requests cannot reserve it simultaneously.
            $checkout = Checkout::query()
                ->whereKey($checkoutId)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($checkout->status, ['completed', 'cancelled'], true)) {
                throw ValidationException::withMessages([
                    'checkout' => [
                        'This checkout can no longer be reserved.',
                    ],
                ]);
            }

            $groups = $checkout->groups()
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            // Do not reserve stock again while a previous payment
            // attempt still requires gateway reconciliation.
            foreach ($groups as $group) {
                if (!in_array($group->status, ['pending', 'expired'], true)) {
                    continue;
                }

                $latestPayment = Payment::query()
                    ->where('checkout_group_id', $group->id)
                    ->orderByDesc('id')
                    ->first();

                if ($latestPayment?->status === 'reconciliation_required') {
                    throw ValidationException::withMessages([
                        'payment' => [
                            'The previous payment attempt requires reconciliation before this checkout can be reserved again.',
                        ],
                    ]);
                }
            }
            if ($groups->isEmpty()) {
                throw ValidationException::withMessages([
                    'checkout' => ['This checkout has no payment groups.'],
                ]);
            }

            // Only these groups are allowed to receive new reservations.
            $groupsToReserve = $groups->filter(
                fn ($group) => in_array(
                    $group->status,
                    ['pending', 'expired'],
                    true
                )
            )->values();

            // These groups already have valid reservations.
            $activeGroups = $groups->filter(
                fn ($group) =>
                    in_array(
                        $group->status,
                        ['reserved', 'pending_payment'],
                        true
                    ) &&
                    $group->expires_at &&
                    $group->expires_at->isFuture()
            )->values();

            $allowedStatuses = [
                'pending',
                'expired',
                'reserved',
                'pending_payment',
                'completed',
                'cancelled',
            ];

            // Reject unknown or inconsistent group states.
            foreach ($groups as $group) {
                if (!in_array($group->status, $allowedStatuses, true)) {
                    throw ValidationException::withMessages([
                        'checkout' => [
                            'One or more checkout groups have an invalid status.',
                        ],
                    ]);
                }

                if (
                    in_array($group->status, ['reserved', 'pending_payment'], true) &&
                    (!$group->expires_at || !$group->expires_at->isFuture())
                ) {
                    throw ValidationException::withMessages([
                        'checkout' => [
                            'A payment group has an invalid reservation state. Please try again.',
                        ],
                    ]);
                }
            }

            // Verify that existing active groups still have matching reservation records.
            $activeGroups->load('items');

            foreach ($activeGroups as $group) {
                if ($group->items->isEmpty()) {
                    throw ValidationException::withMessages([
                        'checkout_group' => [
                            'An active checkout group contains no items.',
                        ],
                    ]);
                }

                $requiredQuantities = $group->items
                    ->groupBy('shop_product_id')
                    ->map(fn ($items) => (int) $items->sum('quantity'));

                $reservations = StockReservation::query()
                    ->where('checkout_group_id', $group->id)
                    ->where('status', 'active')
                    ->where('expires_at', '>', $now)
                    ->orderBy('shop_product_id')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $reservedQuantities = $reservations
                    ->groupBy('shop_product_id')
                    ->map(fn ($rows) => (int) $rows->sum('quantity'));

                if (
                    $reservations->isEmpty() ||
                    $requiredQuantities->count() !== $reservedQuantities->count()
                ) {
                    throw ValidationException::withMessages([
                        'reservation' => [
                            'An existing checkout reservation is inconsistent. Please contact support.',
                        ],
                    ]);
                }

                foreach ($requiredQuantities as $productId => $quantity) {
                    if (
                        (int) ($reservedQuantities[$productId] ?? 0) !==
                        (int) $quantity
                    ) {
                        throw ValidationException::withMessages([
                            'reservation' => [
                                'An existing checkout reservation does not match its items.',
                            ],
                        ]);
                    }
                }
            }


            // If no group needs a new reservation, return the existing state.
            if ($groupsToReserve->isEmpty()) {
                if ($activeGroups->isNotEmpty()) {
                    return $checkout->fresh([
                        'groups.stockReservations',
                    ]);
                }

                throw ValidationException::withMessages([
                    'checkout' => [
                        'This checkout has no groups available for reservation.',
                    ],
                ]);
            }

            // Load products only for groups that need new reservations.
            $groupsToReserve->load([
                'items.shopProduct.shop.owner',
                'items.shopProduct.product.category',
            ]);

            $allItems = $groupsToReserve->flatMap(
                fn ($group) => $group->items
            );

            if ($allItems->isEmpty()) {
                throw ValidationException::withMessages([
                    'checkout' => ['This checkout contains no products.'],
                ]);
            }


            // Combine quantities for the same shop product across groups
            // that need new reservations.
            $quantities = $allItems
                ->groupBy('shop_product_id')
                ->map(fn ($items) => (int) $items->sum('quantity'));

            $productIds = $quantities->keys()->sort()->values();

            // Lock every relevant inventory row in a consistent order.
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
            // Load current shop and product information after acquiring inventory locks.
            $products->load([
                'shop',
                'product.category',
            ]);

            // Revalidate every checkout item using the locked inventory records.
            foreach ($groupsToReserve as $group) {
                foreach ($group->items as $item) {
                    $product = $products->get($item->shop_product_id);
                    $shop = $product?->shop;

                    if (!$product || !$shop || !$product->product) {
                        throw ValidationException::withMessages([
                            'items' => [
                                'A product in this checkout is no longer available.',
                            ],
                        ]);
                    }

                    if (!$shop->canAcceptOrders()) {
                        throw ValidationException::withMessages([
                            'shop' => [
                                "{$shop->shop_name} cannot currently accept orders.",
                            ],
                        ]);
                    }

                    if (!$shop->supportsCheckoutGroup($group->payment_method)) {
                        throw ValidationException::withMessages([
                            'payment_method' => [
                                "{$shop->shop_name} no longer supports this checkout method.",
                            ],
                        ]);
                    }

                    if (!$product->is_available) {
                        throw ValidationException::withMessages([
                            'stock' => [
                                "{$product->product->name} is unavailable.",
                            ],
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
            }


            // Count active reservations belonging to all customers.
            // This includes reservations from other active groups.
            $reservedQuantities = StockReservation::query()
                ->whereIn('shop_product_id', $productIds)
                ->where('status', 'active')
                ->where('expires_at', '>', $now)
                ->selectRaw('shop_product_id, SUM(quantity) as reserved_quantity')
                ->groupBy('shop_product_id')
                ->pluck('reserved_quantity', 'shop_product_id');

            // Count this customer's recent attempts for these products.
            $recentAttempts = StockReservation::query()
                ->whereIn('shop_product_id', $productIds)
                ->whereHas(
                    'checkoutGroup.checkout',
                    fn ($query) => $query->where('user_id', $user->id)
                )
                ->where(
                    'created_at',
                    '>=',
                    $now->copy()->subMinutes(self::ATTEMPT_WINDOW_MINUTES)
                )
                ->get()
                ->groupBy('shop_product_id');

            // Validate stock and retry limits before creating reservations.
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
                        $reservation->expires_at &&
                        $reservation->expires_at->isFuture()
                );

                if ($hasActiveOwnReservation) {
                    throw ValidationException::withMessages([
                        'reservation' => [
                            'You already have an active reservation for this product.',
                        ],
                    ]);
                }

                $alreadyReserved = (int) (
                    $reservedQuantities[$productId] ?? 0
                );

                $availableStock = (int) $product->stock - $alreadyReserved;

                if ($requiredQuantity > $availableStock) {
                    throw ValidationException::withMessages([
                        'stock' => [
                            "Insufficient available stock for {$product->product->name}.",
                        ],
                    ]);
                }
            }

            // Create reservations only for groups that need them.
            $expiresAt = $now->copy()->addMinutes(
                self::RESERVATION_MINUTES
            );

            foreach ($groupsToReserve as $group) {
                $groupItems = $group->items
                    ->groupBy('shop_product_id')
                    ->map(fn ($items) => (int) $items->sum('quantity'));

                foreach ($groupItems as $productId => $quantity) {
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
            }

            $this->syncCheckoutStatus($checkout);

            return $checkout->fresh([
                'groups.stockReservations',
            ]);
        }, 3);
    }
    /**
     * Release active reservations for all unfinished groups in a checkout.
     */
    public function releaseCheckout(User $user, int $checkoutId): Checkout
    {
        return DB::transaction(function () use ($user, $checkoutId) {
            $checkout = Checkout::query()
                ->whereKey($checkoutId)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->firstOrFail();

            $groups = $checkout->groups()
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
                
                if ($groups->contains(fn ($group) => $group->status === 'pending_payment')) {
                    throw ValidationException::withMessages([
                        'checkout' => [   'This checkout contains an order awaiting online payment. Its reservation cannot be manually released.',],
                    ]);
                }

            foreach ($groups as $group) {
                // Never release a group whose order placement is complete.
                if ($group->status === 'completed') {
                    continue;
                }

                $group->stockReservations()
                    ->where('status', 'active')
                    ->update([
                        'status' => 'released',
                        'released_at' => now(),
                        'updated_at' => now(),
                    ]);

                // Keep the group retryable. Its previous reservation
                // records remain as an audit trail.
                if ($group->status === 'reserved') {
                    $group->update([
                        'status' => 'pending',
                        'expires_at' => null,
                    ]);
                }
            }

            $this->syncCheckoutStatus($checkout);

            return $checkout->fresh([
                'groups.stockReservations',
            ]);
        }, 3);
    }

    /**
     * Mark expired reservation records and their groups as expired.
     */
    
    public function expireDue(): void
    {
        $now = now();

        $dueGroups = CheckoutGroup::query()
            ->whereIn('status', ['reserved', 'pending_payment'])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now)
            ->orderBy('checkout_id')
            ->orderBy('id')
            ->get(['id', 'checkout_id']);

        foreach ($dueGroups as $dueGroup) {
            DB::transaction(function () use ($dueGroup, $now) {
                // Always lock checkout before its groups and reservations.
                $checkout = Checkout::query()
                    ->whereKey($dueGroup->checkout_id)
                    ->lockForUpdate()
                    ->first();

                if (!$checkout) {
                    return;
                }

                $group = CheckoutGroup::query()
                    ->whereKey($dueGroup->id)
                    ->where('checkout_id', $checkout->id)
                    ->lockForUpdate()
                    ->first();

                if (
                    !$group ||
                    !in_array($group->status, ['reserved', 'pending_payment'], true) ||
                    !$group->expires_at ||
                    $group->expires_at->gt($now)
                ) {
                    return;
                }

                // Expire every active reservation belonging to this group.
                // A pending gateway attempt may already have collected money.
                // Do not assume it failed just because the reservation expired.
                $payments = \App\Models\Payment::query()
                    ->where('checkout_group_id', $group->id)
                    ->whereIn('status', ['pending', 'initiating'])
                    ->lockForUpdate()
                    ->get();

                foreach ($payments as $payment) {
                    $payment->update([
                        'status' => 'reconciliation_required',
                        'raw_response' => array_merge(
                            $payment->raw_response ?? [],
                            [
                                'reconciliation_reason' => 'checkout_reservation_expired',
                                'reservation_expired_at' => $now->toIso8601String(),
                            ]
                        ),
                    ]);
                }
                $group->stockReservations()
                    ->where('status', 'active')
                    ->lockForUpdate()
                    ->get()
                    ->each(function ($reservation) use ($now) {
                        $reservation->update([
                            'status' => 'expired',
                            'released_at' => $now,
                        ]);
                    });
                $group->update([
                    'status' => 'expired',
                    'expires_at' => null,
                ]);
                // Preserve any orders already created for this group.
                 $this->syncCheckoutStatus($checkout);
            }, 3);
        }
    }


/**
 * Recalculate checkout status from the current payment-group states.
 */
    private function syncCheckoutStatus(Checkout $checkout): void
    {
        $statuses = $checkout->groups()->pluck('status');

        if ($statuses->isEmpty()) {
            return;
        }

        if ($statuses->every(fn ($status) => $status === 'completed')) {
            $checkout->update([
                'status' => 'completed',
                'completed_at' => $checkout->completed_at ?? now(),
            ]);

            return;
        }

        if ($statuses->contains('completed')) {
            $checkout->update([
                'status' => 'partially_completed',
            ]);

            return;
        }

        if ($statuses->contains(fn ($status) =>
            in_array($status, ['reserved', 'pending_payment'], true)
        )) {
            $checkout->update([
                'status' => 'reserved',
            ]);

            return;
        }

        if ($statuses->every(fn ($status) => $status === 'cancelled')) {
            $checkout->update([
                'status' => 'cancelled',
                'cancelled_at' => $checkout->cancelled_at ?? now(),
            ]);

            return;
        }

        // Pending, expired, or mixed unfinished groups have no active reservation.
        $checkout->update([
            'status' => 'draft',
        ]);
    }


}
