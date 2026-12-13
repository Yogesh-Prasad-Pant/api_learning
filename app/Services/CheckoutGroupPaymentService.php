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
use Illuminate\Support\Facades\Log;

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

            // The provider must be a supported online payment provider.
            if (!in_array($method, ['esewa', 'khalti'], true)) {
                throw ValidationException::withMessages([
                    'payment_method' => ['Unsupported online payment method.'],
                ]);
            }

            // eSewa and Khalti are providers, not checkout group categories.
            if ($group->payment_method !== 'online') {
                throw ValidationException::withMessages([
                    'payment_method' => [
                        'Online payment can only be initiated for an online checkout group.',
                    ],
                ]);
            }

            if (
                $group->status !== 'pending_payment' ||
                !$group->expires_at ||
                $group->expires_at->lte(now())
            ) {
                throw ValidationException::withMessages([
                    'checkout_group' => ['This checkout group is not awaiting payment or its reservation has expired.'],
                ]);
            }

            $orders = Order::query()
            ->where('checkout_group_id', $group->id)
            ->with('shop.owner')
            ->orderBy('id')
            ->get();

            if ($orders->isEmpty()) {
                throw ValidationException::withMessages([
                    'orders' => ['No orders were found for this checkout group.'],
                ]);
            }
            $unsupportedShop = $orders->first(function ($order) use ($method) {
                $shop = $order->shop;

                return !$shop
                    || !$shop->canAcceptOrders()
                    || !$shop->acceptsPaymentMethod($method);
            });

            if ($unsupportedShop) {
                throw ValidationException::withMessages([
                    'payment_method' => [
                        'The selected payment provider is not accepted by every shop in this checkout group, or a shop can no longer accept orders.',
                    ],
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

            $latestPayment = Payment::query()
                ->where('checkout_group_id', $group->id)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($latestPayment) {
                if ($latestPayment->status === 'successful') {
                    throw ValidationException::withMessages([
                        'payment' => ['This checkout group has already been paid.'],
                    ]);
                }

                                
                if (in_array($latestPayment->status, [
                    'pending',
                    'initiating',
                ], true)) {
                    if ($latestPayment->payment_method !== $method) {
                        throw ValidationException::withMessages([
                            'payment_method' => [
                                "A {$latestPayment->payment_method} payment attempt is already in progress. Please complete or resolve that attempt before choosing another provider.",
                            ],
                        ]);
                    }

                    return $latestPayment;
                }


                if ($latestPayment->status === 'reconciliation_required') {
                    throw ValidationException::withMessages([
                        'payment' => ['The previous payment attempt requires reconciliation before another attempt can be started.'],
                    ]);
                }

                if (!in_array($latestPayment->status, [
                    'failed',
                    'expired',
                    'superseded',
                ], true)) {
                    throw ValidationException::withMessages([
                        'payment' => ['The previous payment attempt must be reviewed before retrying.'],
                    ]);
                }
            }

            return Payment::create([
                'checkout_group_id' => $group->id,

                // Store the actual provider used for this transaction.
                'payment_method' => $method,

                'transaction_code' => strtoupper($method) . '-' . Str::uuid(),
                'amount' => $amount,
                'status' => 'pending',
            ]);
        }, 3);
    }
    public function prepareKhaltiInitiation(int $paymentId): array
    {
        return DB::transaction(function () use ($paymentId) {
            $payment = Payment::query()
                ->whereKey($paymentId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($payment->payment_method !== 'khalti') {
                throw ValidationException::withMessages([
                    'payment' => ['This is not a Khalti payment.'],
                ]);
            }

            if (
                $payment->status === 'pending' &&
                !empty($payment->raw_response['payment_url']) &&
                !empty($payment->gateway_reference)
            ) {
                return [
                    'state' => 'ready',
                    'payment_url' => $payment->raw_response['payment_url'],
                    'pidx' => $payment->gateway_reference,
                ];
            }

            if ($payment->status === 'initiating') {
                return ['state' => 'in_progress'];
            }

            if ($payment->status !== 'pending') {
                return ['state' => 'blocked'];
            }

            $payment->update([
                'status' => 'initiating',
            ]);

            return ['state' => 'initiate'];
        }, 3);
    }

    public function storeKhaltiInitiation(int $paymentId, array $gatewayResponse): void {
        DB::transaction(function () use ($paymentId, $gatewayResponse) {
            $payment = Payment::query()
                ->whereKey($paymentId)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $payment->status !== 'initiating' ||
                empty($gatewayResponse['pidx']) ||
                empty($gatewayResponse['payment_url'])
            ) {
                throw new \RuntimeException(
                    'The Khalti payment attempt is not ready to be saved.'
                );
            }

            $payment->update([
                'status' => 'pending',
                'gateway_reference' => $gatewayResponse['pidx'],
                'raw_response' => $gatewayResponse,
            ]);
        }, 3);
    }

    public function markKhaltiInitiationUncertain(int $paymentId, string $message): void {
        Payment::query()
            ->whereKey($paymentId)
            ->where('status', 'initiating')
            ->update([
                'status' => 'reconciliation_required',
                'raw_response' => ['initiation_error' => $message,],
                'updated_at' => now(),
            ]);
    }

    public function markAttemptTerminal(int $paymentId, string $status, array $gatewayResponse): void {
        if (!in_array($status, ['failed', 'expired'], true)) {
            throw new \InvalidArgumentException('Invalid terminal payment status.');
        }

        Payment::query()
            ->whereKey($paymentId)
            ->whereIn('status', [
                'pending',
                'reconciliation_required',
            ])
            ->update([
                'status' => $status,
                'raw_response' => $gatewayResponse,
                'updated_at' => now(),
            ]);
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
                    ->with('shop.owner')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $unsupportedShop = $orders->first(function ($order) use ($payment) {
                            $shop = $order->shop;

                            return !$shop
                                || !$shop->canAcceptOrders()
                                || !$shop->acceptsPaymentMethod($payment->payment_method);
                        });

                        if ($unsupportedShop) {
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
                // Protect reservations belonging to other checkout groups too.
                $allActiveReservations = StockReservation::query()
                    ->whereIn('shop_product_id', $productIds)
                    ->where('status', 'active')
                    ->where('expires_at', '>', now())
                    ->selectRaw('shop_product_id, SUM(quantity) as reserved_quantity')
                    ->groupBy('shop_product_id')
                    ->pluck('reserved_quantity', 'shop_product_id');

                foreach ($reservedQuantities as $productId => $quantity) {
                    $product = $products->get($productId);
                    $allReserved = (int) ($allActiveReservations[$productId] ?? 0);

                    if (!$product || (int) $product->stock < $allReserved) {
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

            // Send notifications only after the transaction commits.
            if ($result['completed'] && $result['notify']) {
                $orders = Order::query()
                    ->whereIn('id', $result['order_ids'])
                    ->with(['user', 'shop.owner', 'orderItems'])
                    ->get();

                foreach ($orders as $order) {
                    try {
                        $order->user?->notify(
                            new OrderPlacedNotification($order)
                        );
                    } catch (\Throwable $e) {
                        Log::error('Customer order notification failed.', [
                            'order_id' => $order->id,
                            'message' => $e->getMessage(),
                        ]);
                    }

                    try {
                        if ($order->shop?->owner) {
                            $order->shop->owner->notify(
                                new AdminNewOrderNotification($order)
                            );
                        }
                    } catch (\Throwable $e) {
                        Log::error('Admin order notification failed.', [
                            'order_id' => $order->id,
                            'message' => $e->getMessage(),
                        ]);
                    }
                }
            }


            return $result['completed'];
        }
}
