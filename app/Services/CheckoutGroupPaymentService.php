<?php

namespace App\Services;

use App\Models\Checkout;
use App\Models\CheckoutGroup;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\ShopProduct;
use App\Models\StockReservation;
use App\Notifications\AdminNewOrderNotification;
use App\Notifications\OrderPlacedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CheckoutGroupPaymentService
{
    public function createPayment($user, int $groupId, string $method): Payment
    {
        return DB::transaction(function () use ($user, $groupId, $method) {
            $groupReference = CheckoutGroup::query()
                ->whereKey($groupId)
                ->whereHas('checkout', fn ($q) => $q->where('user_id', $user->id))
                ->firstOrFail();

            $checkout = Checkout::query()
                ->whereKey($groupReference->checkout_id)
                ->lockForUpdate()
                ->firstOrFail();

            $group = CheckoutGroup::query()
                ->whereKey($groupId)
                ->where('checkout_id', $checkout->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (!in_array($method, ['esewa', 'khalti'], true)) {
                throw ValidationException::withMessages([
                    'payment_method' => ['Unsupported online payment method.'],
                ]);
            }

            if ($group->payment_method !== $method) {
                throw ValidationException::withMessages([
                    'payment_method' => ['Payment method does not match this checkout group.'],
                ]);
            }

            if ($group->status !== 'pending_payment') {
                throw ValidationException::withMessages([
                    'checkout_group' => ['This checkout group is not awaiting payment.'],
                ]);
            }

            if (!$group->expires_at || $group->expires_at->lte(now())) {
                throw ValidationException::withMessages([
                    'reservation' => ['The stock reservation has expired.'],
                ]);
            }

            $orders = Order::query()
                ->where('checkout_group_id', $group->id)
                ->orderBy('id')
                ->get();

            if ($orders->isEmpty()) {
                throw ValidationException::withMessages([
                    'orders' => ['No orders were found for this checkout group.'],
                ]);
            }

            if ($orders->contains(fn ($order) => $order->payment_status === 'paid')) {
                throw ValidationException::withMessages([
                    'payment' => ['This checkout group has already been paid.'],
                ]);
            }

            $amount = round((float) $orders->sum('total_price'), 2);

            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'payment' => ['The payment amount is invalid.'],
                ]);
            }

            // Every new initiation is a separate payment attempt.
            // A late success from an older attempt will require reconciliation.
            Payment::query()
                ->where('checkout_group_id', $group->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'superseded',
                    'updated_at' => now(),
                ]);

            return Payment::create([
                'checkout_group_id' => $group->id,
                'payment_method' => $method,
                'transaction_code' => strtoupper($method) . '-' . Str::uuid(),
                'amount' => $amount,
                'status' => 'pending',
            ]);
        }, 3);
    }

    public function completePayment(
        int $paymentId,
        string $gatewayReference,
        array $gatewayResponse
    ): bool {
        $paymentReference = Payment::query()->findOrFail($paymentId);

        $result = DB::transaction(function () use (
            $paymentId,
            $paymentReference,
            $gatewayReference,
            $gatewayResponse
        ) {
            // Lock order follows CheckoutReservationService:
            // checkout -> group -> payment -> reservations -> products.
            $groupReference = CheckoutGroup::query()
                ->findOrFail($paymentReference->checkout_group_id);

            $checkout = Checkout::query()
                ->whereKey($groupReference->checkout_id)
                ->lockForUpdate()
                ->firstOrFail();

            $group = CheckoutGroup::query()
                ->whereKey($groupReference->id)
                ->where('checkout_id', $checkout->id)
                ->lockForUpdate()
                ->firstOrFail();

            $payment = Payment::query()
                ->whereKey($paymentId)
                ->where('checkout_group_id', $group->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($payment->status === 'successful') {
                return [
                    'completed' => true,
                    'notify' => false,
                    'order_ids' => [],
                ];
            }

            if ($payment->status !== 'pending') {
                $payment->update([
                    'status' => 'reconciliation_required',
                    'gateway_reference' => $gatewayReference,
                    'raw_response' => $gatewayResponse,
                ]);

                return [
                    'completed' => false,
                    'notify' => false,
                    'order_ids' => [],
                ];
            }

            if (
                $group->status !== 'pending_payment' ||
                !$group->expires_at ||
                $group->expires_at->lte(now())
            ) {
                $payment->update([
                    'status' => 'reconciliation_required',
                    'gateway_reference' => $gatewayReference,
                    'raw_response' => $gatewayResponse,
                ]);

                return [
                    'completed' => false,
                    'notify' => false,
                    'order_ids' => [],
                ];
            }

            $orders = Order::query()
                ->where('checkout_group_id', $group->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if (
                $orders->isEmpty() ||
                $orders->contains(fn ($order) =>
                    $order->payment_status !== 'unpaid' ||
                    $order->status !== 'pending'
                )
            ) {
                $payment->update([
                    'status' => 'reconciliation_required',
                    'gateway_reference' => $gatewayReference,
                    'raw_response' => $gatewayResponse,
                ]);

                return [
                    'completed' => false,
                    'notify' => false,
                    'order_ids' => [],
                ];
            }

            $orderTotal = round((float) $orders->sum('total_price'), 2);
            $paymentTotal = round((float) $payment->amount, 2);

            if ($orderTotal !== $paymentTotal) {
                $payment->update([
                    'status' => 'reconciliation_required',
                    'gateway_reference' => $gatewayReference,
                    'raw_response' => $gatewayResponse,
                ]);

                return [
                    'completed' => false,
                    'notify' => false,
                    'order_ids' => [],
                ];
            }

            $reservations = StockReservation::query()
                ->where('checkout_group_id', $group->id)
                ->orderBy('shop_product_id')
                ->lockForUpdate()
                ->get();

            if (
                $reservations->isEmpty() ||
                $reservations->contains(fn ($reservation) =>
                    $reservation->status !== 'active' ||
                    !$reservation->expires_at ||
                    $reservation->expires_at->lte(now())
                )
            ) {
                $payment->update([
                    'status' => 'reconciliation_required',
                    'gateway_reference' => $gatewayReference,
                    'raw_response' => $gatewayResponse,
                ]);

                return [
                    'completed' => false,
                    'notify' => false,
                    'order_ids' => [],
                ];
            }

            $reservedQuantities = $reservations
                ->groupBy('shop_product_id')
                ->map(fn ($rows) => (int) $rows->sum('quantity'));

            $orderedQuantities = $orders
                ->flatMap(fn ($order) => $order->orderItems)
                ->groupBy('shop_product_id')
                ->map(fn ($rows) => (int) $rows->sum('quantity'));

            if (
                $orderedQuantities->contains(fn ($quantity, $id) =>
                    !$id || (int) ($reservedQuantities[$id] ?? 0) !== $quantity
                ) ||
                $reservedQuantities->count() !== $orderedQuantities->count()
            ) {
                $payment->update([
                    'status' => 'reconciliation_required',
                    'gateway_reference' => $gatewayReference,
                    'raw_response' => $gatewayResponse,
                ]);

                return [
                    'completed' => false,
                    'notify' => false,
                    'order_ids' => [],
                ];
            }

            $productIds = $reservedQuantities->keys()->sort()->values();

            $products = ShopProduct::query()
                ->whereIn('id', $productIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($products->count() !== $productIds->count()) {
                $payment->update([
                    'status' => 'reconciliation_required',
                    'gateway_reference' => $gatewayReference,
                    'raw_response' => $gatewayResponse,
                ]);

                return [
                    'completed' => false,
                    'notify' => false,
                    'order_ids' => [],
                ];
            }

            foreach ($reservedQuantities as $productId => $quantity) {
                $product = $products->get($productId);

                if (!$product || (int) $product->stock < $quantity) {
                    $payment->update([
                        'status' => 'reconciliation_required',
                        'gateway_reference' => $gatewayReference,
                        'raw_response' => $gatewayResponse,
                    ]);

                    return [
                        'completed' => false,
                        'notify' => false,
                        'order_ids' => [],
                    ];
                }
            }

            // Deduct each reserved quantity exactly once.
            foreach ($reservedQuantities as $productId => $quantity) {
                $product = $products->get($productId);
                $newStock = (int) $product->stock - $quantity;

                $product->update([
                    'stock' => $newStock,
                    'is_available' => $newStock > 0,
                ]);
            }

            foreach ($orders as $order) {
                PaymentAllocation::firstOrCreate(
                    [
                        'payment_id' => $payment->id,
                        'order_id' => $order->id,
                    ],
                    [
                        'amount' => $order->total_price,
                    ]
                );

                // Payment confirmation does not start shop fulfilment.
                $order->update([
                    'payment_status' => 'paid',
                    'status' => 'pending',
                    'transaction_id' => $gatewayReference,
                ]);
            }

            $reservations->each(function ($reservation) {
                $reservation->update([
                    'status' => 'converted',
                    'converted_at' => now(),
                ]);
            });

            $payment->update([
                'status' => 'successful',
                'gateway_reference' => $gatewayReference,
                'raw_response' => $gatewayResponse,
            ]);

            $group->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]);

            $statuses = $checkout->groups()->pluck('status');

            if ($statuses->every(fn ($status) => $status === 'completed')) {
                $checkout->update([
                    'status' => 'completed',
                    'completed_at' => $checkout->completed_at ?? now(),
                ]);
            } elseif ($statuses->contains('completed')) {
                $checkout->update([
                    'status' => 'partially_completed',
                ]);
            }

            return [
                'completed' => true,
                'notify' => true,
                'order_ids' => $orders->pluck('id')->all(),
            ];
        }, 3);

        // Send order notifications only after the database transaction commits.
        if ($result['completed'] && $result['notify']) {
            $orders = Order::query()
                ->whereIn('id', $result['order_ids'])
                ->with(['user', 'shop.owner', 'orderItems'])
                ->get();

            foreach ($orders as $order) {
                $order->user?->notify(new OrderPlacedNotification($order));

                if ($order->shop?->owner) {
                    $order->shop->owner->notify(
                        new AdminNewOrderNotification($order)
                    );
                }
            }
        }

        return $result['completed'];
    }
}
