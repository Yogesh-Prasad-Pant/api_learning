<?php

namespace App\Services;

use App\Models\CheckoutGroup;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\ShopProduct;
use App\Models\StockReservation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CheckoutGroupPaymentService
{
    public function createPayment($user, int $groupId, string $method): Payment
    {
        return DB::transaction(function () use ($user, $groupId, $method) {
            $group = CheckoutGroup::query()
                ->whereHas('checkout', fn ($q) => $q->where('user_id', $user->id))
                ->lockForUpdate()
                ->findOrFail($groupId);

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

            if ($group->orders()->doesntExist()) {
                throw ValidationException::withMessages([
                    'orders' => ['No orders were found for this checkout group.'],
                ]);
            }

            if ($group->orders()->where('payment_status', 'paid')->exists()) {
                throw ValidationException::withMessages([
                    'payment' => ['This checkout group has already been paid.'],
                ]);
            }

            $existing = Payment::query()
                ->where('checkout_group_id', $group->id)
                ->where('status', 'pending')
                ->latest()
                ->first();

            if ($existing) {
                return $existing;
            }

            return Payment::create([
                'checkout_group_id' => $group->id,
                'payment_method' => $method,
                'transaction_code' => strtoupper($method) . '-' . (string) \Illuminate\Support\Str::uuid(),
                'amount' => $group->total_amount,
                'status' => 'pending',
            ]);
        }, 3);
    }

    public function completePayment(
        int $paymentId,
        string $gatewayReference,
        array $gatewayResponse
    ): bool {
        return DB::transaction(function () use (
            $paymentId,
            $gatewayReference,
            $gatewayResponse
        ) {
            $payment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($paymentId);

            if ($payment->status === 'successful') {
                return true;
            }

            if ($payment->status !== 'pending') {
                return false;
            }

            $group = CheckoutGroup::query()
                ->lockForUpdate()
                ->findOrFail($payment->checkout_group_id);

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

                return false;
            }

            $orders = Order::query()
                ->where('checkout_group_id', $group->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($orders->isEmpty()) {
                $payment->update([
                    'status' => 'reconciliation_required',
                    'gateway_reference' => $gatewayReference,
                    'raw_response' => $gatewayResponse,
                ]);

                return false;
            }

            $orderTotal = round((float) $orders->sum('total_price'), 2);
            $paymentTotal = round((float) $payment->amount, 2);

            if ($orderTotal !== $paymentTotal) {
                $payment->update([
                    'status' => 'reconciliation_required',
                    'gateway_reference' => $gatewayReference,
                    'raw_response' => $gatewayResponse,
                ]);

                return false;
            }

            $reservations = StockReservation::query()
                ->where('checkout_group_id', $group->id)
                ->where('status', 'active')
                ->orderBy('shop_product_id')
                ->lockForUpdate()
                ->get();

            if (
                $reservations->isEmpty() ||
                $reservations->contains(
                    fn ($reservation) => !$reservation->expires_at ||
                        $reservation->expires_at->lte(now())
                )
            ) {
                $payment->update([
                    'status' => 'reconciliation_required',
                    'gateway_reference' => $gatewayReference,
                    'raw_response' => $gatewayResponse,
                ]);

                return false;
            }

            $required = $reservations
                ->groupBy('shop_product_id')
                ->map(fn ($rows) => (int) $rows->sum('quantity'));

            $products = ShopProduct::query()
                ->whereIn('id', $required->keys())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($required as $productId => $quantity) {
                $product = $products->get($productId);

                if (!$product || $product->stock < $quantity) {
                    $payment->update([
                        'status' => 'reconciliation_required',
                        'gateway_reference' => $gatewayReference,
                        'raw_response' => $gatewayResponse,
                    ]);

                    return false;
                }
            }

            foreach ($required as $productId => $quantity) {
                $product = $products->get($productId);
                $newStock = $product->stock - $quantity;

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

                $order->update([
                    'payment_status' => 'paid',
                    'status' => 'processing',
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

            $checkout = $group->checkout;

            $statuses = $checkout->groups()->pluck('status');

            if ($statuses->every(fn ($status) => $status === 'completed')) {
                $checkout->update([
                    'status' => 'completed',
                    'completed_at' => now(),
                ]);
            } elseif ($statuses->contains('completed')) {
                $checkout->update(['status' => 'partially_completed']);
            }

            return true;
        }, 3);
    }
}
