<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentRefund;
use App\Models\StockAdjustment;
use App\Notifications\CustomerQuantityApprovalNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderFulfillmentService
{
    public function __construct(
        private StockAdjustmentService $stockAdjustments,
        private DeliveryService $deliveries
    ) {}

    public function submitShopDecisions(
        Order $order,
        array $decisions,
        Admin $actor
    ): Order {
        return DB::transaction(function () use ($order, $decisions, $actor) {
            $order = Order::with('orderItems')
                ->lockForUpdate()
                ->findOrFail($order->id);

            if ($order->fulfillment_status !== 'pending') {
                throw ValidationException::withMessages([
                    'order' => ['Shop decisions have already been submitted.'],
                ]);
            }

            if (
                $order->payment_method !== 'cod' &&
                $order->payment_status !== 'paid'
            ) {
                throw ValidationException::withMessages([
                    'payment' => ['The order must be paid before fulfilment.'],
                ]);
            }

            $seen = [];

            foreach ($decisions as $decision) {
                $item = $order->orderItems->firstWhere(
                    'id',
                    $decision['order_item_id']
                );

                if (!$item || isset($seen[$item->id])) {
                    throw ValidationException::withMessages([
                        'items' => ['An order item is invalid or duplicated.'],
                    ]);
                }

                $seen[$item->id] = true;

                if ($item->status !== 'pending') {
                    throw ValidationException::withMessages([
                        'items' => ['An item decision has already been submitted.'],
                    ]);
                }

                $accepted = (int) $decision['accepted_quantity'];
                $rejected = (int) $item->quantity - $accepted;

                if ($accepted < 0 || $accepted > $item->quantity) {
                    throw ValidationException::withMessages([
                        'items' => ['Accepted quantity is invalid.'],
                    ]);
                }

                if ($rejected > 0 && empty($decision['rejection_reason'])) {
                    throw ValidationException::withMessages([
                        'items' => ['A rejection reason is required.'],
                    ]);
                }

                $partial = $accepted > 0 && $rejected > 0;

                $item->update([
                    'accepted_quantity' => $accepted,
                    'rejected_quantity' => $rejected,
                    'status' => $accepted === 0
                        ? 'rejected'
                        : ($partial ? 'partially_accepted' : 'accepted'),
                    'rejection_reason' => $decision['rejection_reason'] ?? null,
                    'customer_decision' => $partial ? 'pending' : 'not_required',
                    'customer_approval_expires_at' => $partial
                        ? now()->addHours(12)
                        : null,
                    'fulfillment_status' => $accepted > 0
                        ? 'accepted'
                        : 'cancelled',
                ]);

                if ($rejected > 0) {
                    $reference = "order-item-{$item->id}-shop-rejection";

                    $this->stockAdjustments->increase(
                        $item,
                        $rejected,
                        'shop_rejected_quantity',
                        $reference,
                        $actor
                    );

                    $this->recordReduction(
                        $order,
                        $item,
                        $rejected,
                        'Shop rejected quantity',
                        'shop',
                        $reference
                    );
                }
            }

            if (count($seen) !== $order->orderItems->count()) {
                throw ValidationException::withMessages([
                    'items' => ['A decision is required for every order item.'],
                ]);
            }

            $hasPending = $order->orderItems()
                ->where('customer_decision', 'pending')
                ->exists();

            $acceptedTotal = (int) $order->orderItems()
                ->sum('accepted_quantity');

            $order->update([
                'fulfillment_status' => $hasPending
                    ? 'awaiting_customer_approval'
                    : ($acceptedTotal > 0 ? 'accepted' : 'cancelled'),
                'status' => $acceptedTotal > 0 ? 'processing' : 'cancelled',
                'cancelled_at' => $acceptedTotal > 0 ? null : now(),
                'fulfillment_completed_at' => $acceptedTotal > 0 ? null : now(),
            ]);

            $order->load('user');

           if ($hasPending && $order->user) {
                DB::afterCommit(function () use ($order) {
                    $order->user->notify(
                        new CustomerQuantityApprovalNotification($order)
                    );
                });
            }

            return $order->fresh(['orderItems']);
        }, 3);
    }

    public function resolveCustomerDecisions(
        Order $order,
        array $decisions
    ): Order {
        return DB::transaction(function () use ($order, $decisions) {
            $order = Order::with('orderItems')
                ->lockForUpdate()
                ->findOrFail($order->id);

            $seen = [];

            foreach ($decisions as $decision) {
                $item = $order->orderItems->firstWhere(
                    'id',
                    $decision['order_item_id']
                );

                if (
                    !$item ||
                    isset($seen[$item->id]) ||
                    $item->customer_decision !== 'pending'
                ) {
                    throw ValidationException::withMessages([
                        'items' => ['An item is not awaiting this customer decision.'],
                    ]);
                }

                $seen[$item->id] = true;

                if ($item->customer_approval_expires_at?->isPast()) {
                    throw ValidationException::withMessages([
                        'items' => ['The approval period has expired.'],
                    ]);
                }

                if ($decision['decision'] === 'approved') {
                    $item->update([
                        'customer_decision' => 'approved',
                        'customer_decided_at' => now(),
                        'fulfillment_status' => 'accepted',
                    ]);

                    continue;
                }

                $quantity = (int) $item->accepted_quantity;

                if ($quantity > 0) {
                    $reference = "order-item-{$item->id}-customer-rejection";

                    $this->stockAdjustments->increase(
                        $item,
                        $quantity,
                        'customer_rejected_reduced_quantity',
                        $reference
                    );

                    // The original reduction was caused by shop availability.
                    $this->recordReduction(
                        $order,
                        $item,
                        $quantity,
                        'Customer rejected reduced quantity',
                        'shop',
                        $reference
                    );
                }

                $item->update([
                    'accepted_quantity' => 0,
                    'rejected_quantity' => $item->quantity,
                    'customer_decision' => 'rejected',
                    'customer_decided_at' => now(),
                    'fulfillment_status' => 'cancelled',
                ]);
            }

            $this->refreshOrderState($order);

            return $order->fresh(['orderItems']);
        }, 3);
    }

    
    public function updateShopStage(
        Order $order,
        string $stage,
        Admin $actor
    ): Order {
        $allowed = [
            'processing' => ['accepted'],
            'packed' => ['processing'],
            'ready_for_pickup' => ['packed'],
        ];

        if (!isset($allowed[$stage])) {
            throw ValidationException::withMessages([
                'status' => ['Invalid fulfilment stage.'],
            ]);
        }

        return DB::transaction(function () use ($order, $stage, $allowed, $actor) {
            $order = Order::with('orderItems')
                ->lockForUpdate()
                ->findOrFail($order->id);

            if ($order->orderItems->contains(
                fn ($item) =>
                    $item->customer_decision === 'pending' ||
                    $item->shop_cancellation_status === 'pending'
            )) {
                throw ValidationException::withMessages([
                    'order' => [
                        'Pending customer approvals or shop cancellation requests must be resolved first.',
                    ],
                ]);
            }

            if (!in_array($order->fulfillment_status, $allowed[$stage], true)) {
                throw ValidationException::withMessages([
                    'status' => ['This fulfilment transition is not allowed.'],
                ]);
            }

            $order->update([
                'fulfillment_status' => $stage,
            ]);

            $order->orderItems()
                ->where('accepted_quantity', '>', 0)
                ->update([
                    'fulfillment_status' => $stage,
                ]);

            if ($stage === 'ready_for_pickup') {
                $this->deliveries->createForOrder($order->fresh(), $actor);
            }

            return $order->fresh(['orderItems', 'delivery']);
        }, 3);
    }


    
    public function requestShopCancellation(
        Order $order,
        OrderItem $item,
        int $quantity,
        string $reason
    ): OrderItem {
        return DB::transaction(function () use (
            $order,
            $item,
            $quantity,
            $reason
        ) {
            $lockedOrder = Order::whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedItem = OrderItem::whereKey($item->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedItem->order_id !== $lockedOrder->id) {
                abort(404);
            }

            // Shop cancellation is allowed only before pickup.
            if (!in_array($lockedOrder->fulfillment_status, [
                'accepted',
                'processing',
                'packed',
            ], true)) {
                throw ValidationException::withMessages([
                    'cancellation' => [
                        'Shop cancellation is only allowed before the order is ready for pickup.',
                    ],
                ]);
            }

            if (
                $lockedItem->shop_cancellation_status === 'pending' ||
                $lockedItem->accepted_quantity <= 0
            ) {
                throw ValidationException::withMessages([
                    'cancellation' => [
                        'This item cannot accept another cancellation request.',
                    ],
                ]);
            }

            $available = (int) $lockedItem->accepted_quantity
                - (int) $lockedItem->delivered_quantity;

            if ($quantity < 1 || $quantity > $available) {
                throw ValidationException::withMessages([
                    'quantity' => ['Cancellation quantity is invalid.'],
                ]);
            }

            $lockedItem->update([
                'shop_cancellation_quantity' => $quantity,
                'shop_cancellation_reason' => $reason,
                'shop_cancellation_status' => 'pending',
                'shop_cancellation_requested_at' => now(),
            ]);

            return $lockedItem->fresh();
        }, 3);
    }


    
    public function decideShopCancellation(
        Order $order,
        OrderItem $item,
        bool $approve,
        Admin $actor,
        ?string $note = null
    ): OrderItem {
        return DB::transaction(function () use (
            $order,
            $item,
            $approve,
            $actor,
            $note
        ) {
            $lockedOrder = Order::whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedItem = OrderItem::whereKey($item->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $lockedItem->order_id !== $lockedOrder->id ||
                $lockedItem->shop_cancellation_status !== 'pending'
            ) {
                throw ValidationException::withMessages([
                    'cancellation' => [
                        'No pending cancellation request was found.',
                    ],
                ]);
            }

            // Recheck the order stage at approval time.
            if (!in_array($lockedOrder->fulfillment_status, [
                'accepted',
                'processing',
                'packed',
            ], true)) {
                throw ValidationException::withMessages([
                    'cancellation' => [
                        'This cancellation request cannot be approved after the order reaches pickup.',
                    ],
                ]);
            }

            $quantity = (int) $lockedItem->shop_cancellation_quantity;

            if ($approve) {
                $available = (int) $lockedItem->accepted_quantity
                    - (int) $lockedItem->delivered_quantity;

                if ($quantity < 1 || $quantity > $available) {
                    throw ValidationException::withMessages([
                        'cancellation' => [
                            'The requested quantity is no longer available for cancellation.',
                        ],
                    ]);
                }

                $reference = 'order-item-' . $lockedItem->id
                    . '-shop-cancel-'
                    . $lockedItem->shop_cancellation_requested_at->timestamp;

                $this->stockAdjustments->increase(
                    $lockedItem,
                    $quantity,
                    'platform_approved_shop_cancellation',
                    $reference,
                    $actor
                );

                $this->recordReduction(
                    $lockedOrder,
                    $lockedItem,
                    $quantity,
                    $note ?? 'Shop cancellation approved',
                    'shop',
                    $reference
                );

                $lockedItem->update([
                    'accepted_quantity' => $lockedItem->accepted_quantity - $quantity,
                    'rejected_quantity' => $lockedItem->rejected_quantity + $quantity,
                    'fulfillment_status' =>
                        ($lockedItem->accepted_quantity - $quantity) > 0
                            ? $lockedItem->fulfillment_status
                            : 'cancelled',
                ]);
            }

            $lockedItem->update([
                'shop_cancellation_status' => $approve ? 'approved' : 'rejected',
                'shop_cancellation_reviewed_at' => now(),
            ]);

            $this->refreshOrderState($lockedOrder);

            return $lockedItem->fresh();
        }, 3);
    }


    public function sendApprovalReminders(): void
    {
        OrderItem::with('order.user')
            ->where('customer_decision', 'pending')
            ->whereNull('customer_approval_reminded_at')
            ->whereBetween(
                'customer_approval_expires_at',
                [now(), now()->addHour()]
            )
            ->chunkById(100, function ($items) {
                foreach ($items as $item) {
                    $item->order?->user?->notify(
                        new CustomerQuantityApprovalNotification(
                            $item->order,
                            true
                        )
                    );

                    $item->update([
                        'customer_approval_reminded_at' => now(),
                    ]);
                }
            });
    }

    
    public function expireCustomerApprovals(): void
    {
        OrderItem::query()
            ->where('customer_decision', 'pending')
            ->where('customer_approval_expires_at', '<=', now())
            ->chunkById(100, function ($items) {
                foreach ($items as $row) {
                    DB::transaction(function () use ($row) {
                        // Consistent lock order: order first, then item.
                        $order = Order::whereKey($row->order_id)
                            ->lockForUpdate()
                            ->first();

                        if (!$order) {
                            return;
                        }

                        $item = OrderItem::whereKey($row->id)
                            ->where('order_id', $order->id)
                            ->lockForUpdate()
                            ->first();

                        if (
                            !$item ||
                            $item->customer_decision !== 'pending' ||
                            !$item->customer_approval_expires_at ||
                            $item->customer_approval_expires_at->isFuture()
                        ) {
                            return;
                        }

                        $quantity = (int) $item->accepted_quantity;

                        if ($quantity > 0) {
                            $reference = "order-item-{$item->id}-customer-timeout";

                            $this->stockAdjustments->increase(
                                $item,
                                $quantity,
                                'customer_no_response_timeout',
                                $reference
                            );

                            $this->recordReduction(
                                $order,
                                $item,
                                $quantity,
                                'Customer did not respond within 12 hours',
                                'shop',
                                $reference
                            );
                        }

                        $item->update([
                            'accepted_quantity' => 0,
                            'rejected_quantity' => $item->quantity,
                            'customer_decision' => 'expired',
                            'customer_decided_at' => now(),
                            'fulfillment_status' => 'cancelled',
                        ]);

                        $this->refreshOrderState($order);
                    }, 3);
                }
            });
    }


   
    private function recordReduction(
        Order $order,
        OrderItem $item,
        int $quantity,
        string $reason,
        string $responsibility,
        string $referenceKey
    ): void {
        if ($quantity < 1) {
            return;
        }

        // Preserve compatibility with existing online refund records.
        if (
            PaymentRefund::where('reference_key', $referenceKey)->exists() ||
            DB::table('order_financial_adjustments')
                ->where('reference_key', $referenceKey)
                ->exists()
        ) {
            return;
        }

        $amount = round((float) $item->unit_price * $quantity, 2);

        $rate = (float) $item->commission_rate;

        if ($rate <= 0) {
            $rate = (float) $order->commission_rate;
        }

        $commissionReduction = round($amount * $rate / 100, 2);
        $vendorReduction = max(0, $amount - $commissionReduction);
        $codReduction = 0;

        $payment = null;

        // The order now stores online/cod, not the payment provider.
        if ($order->payment_method !== 'cod') {
            $allocation = PaymentAllocation::where('order_id', $order->id)
                ->first();

            $payment = $allocation
                ? Payment::find($allocation->payment_id)
                : Payment::where('checkout_group_id', $order->checkout_group_id)
                    ->where('status', 'successful')
                    ->first();

            if (!$payment || $payment->status !== 'successful') {
                throw ValidationException::withMessages([
                    'payment' => [
                        'The successful original payment could not be found.',
                    ],
                ]);
            }
        } else {
            $codReduction = $amount;
        }

        // This record protects both online and COD financial adjustments.
        // The unique reference_key prevents the same reduction being recorded twice.
        DB::table('order_financial_adjustments')->insert([
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'reference_key' => $referenceKey,
            'quantity' => $quantity,
            'amount' => $amount,
            'commission_reduction' => $commissionReduction,
            'vendor_reduction' => $vendorReduction,
            'cod_reduction' => $codReduction,
            'responsibility' => $responsibility,
            'reason' => $reason,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $order->update([
            'commission_amount' => max(
                0,
                round(
                    (float) $order->commission_amount - $commissionReduction,
                    2
                )
            ),
            'vendor_earning' => max(
                0,
                round(
                    (float) $order->vendor_earning - $vendorReduction,
                    2
                )
            ),
        ]);

        if ($order->payment_method === 'cod') {
            $order->update([
                'cod_collectible_amount' => max(
                    0,
                    round(
                        (float) $order->cod_collectible_amount - $amount,
                        2
                    )
                ),
            ]);

            return;
        }

        PaymentRefund::create([
            'payment_id' => $payment->id,
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'responsibility' => $responsibility,
            'reference_key' => $referenceKey,
            'amount' => $amount,
            'reason' => $reason,
            'recipient' => 'customer',

            // Refund goes to the provider that actually processed the payment.
            'destination' => $payment->payment_method,

            'status' => 'pending',
            'requested_at' => now(),
        ]);
    }


    private function refreshOrderState(Order $order): void
    {
        $items = $order->orderItems()->get();

        $pending = $items->contains(
            fn ($item) => $item->customer_decision === 'pending'
        );

        $accepted = (int) $items->sum('accepted_quantity');
        $delivered = (int) $items->sum('delivered_quantity');

        if ($pending) {
            $order->update([
                'fulfillment_status' => 'awaiting_customer_approval',
                'status' => 'processing',
            ]);

            return;
        }

        if ($accepted === 0) {
            $order->update([
                'fulfillment_status' => $delivered > 0 ? 'delivered' : 'cancelled',
                'status' => $delivered > 0 ? 'delivered' : 'cancelled',
                'cancelled_at' => $delivered > 0 ? null : now(),
                'fulfillment_completed_at' => now(),
            ]);

            return;
        }

        $current = $order->fulfillment_status;

        $activeStages = [
            'processing',
            'packed',
            'ready_for_pickup',
            'assigned',
            'picked_up',
            'in_transit',
            'out_for_delivery',
        ];

        $order->update([
            'fulfillment_status' => in_array($current, $activeStages, true)
                ? $current
                : 'accepted',
            'status' => 'processing',
            'cancelled_at' => null,
            'fulfillment_completed_at' => null,
        ]);
    }
}