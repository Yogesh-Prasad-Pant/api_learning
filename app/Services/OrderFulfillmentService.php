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
use App\Notifications\OrderStatusUpdatedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderFulfillmentService
{
    public function __construct(
        private StockAdjustmentService $stockAdjustments,
        private DeliveryService $deliveries
    ) {}

    public function submitShopDecisions(Order $order, array $decisions, Admin $actor): Order
    {
        return DB::transaction(function () use ($order, $decisions, $actor) {
            $order = Order::with('orderItems')->lockForUpdate()->findOrFail($order->id);

            if ($order->fulfillment_status !== 'pending') {
                throw ValidationException::withMessages([
                    'order' => ['Shop decisions have already been submitted.'],
                ]);
            }

            if ($order->payment_method !== 'cod' && $order->payment_status !== 'paid') {
                throw ValidationException::withMessages([
                    'payment' => ['The order must be paid before fulfilment can begin.'],
                ]);
            }

            $seen = [];

            foreach ($decisions as $decision) {
                $item = $order->orderItems->firstWhere('id', $decision['order_item_id']);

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
                        'items' => ['Accepted quantity is outside the ordered quantity.'],
                    ]);
                }

                if ($rejected > 0 && empty($decision['rejection_reason'])) {
                    throw ValidationException::withMessages([
                        'items' => ['A rejection reason is required for reduced quantities.'],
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
                    'customer_approval_expires_at' => $partial ? now()->addHours(12) : null,
                    'fulfillment_status' => $accepted > 0 ? 'accepted' : 'cancelled',
                ]);

                if ($rejected > 0) {
                    $this->stockAdjustments->increase(
                        $item,
                        $rejected,
                        'shop_rejected_quantity',
                        "order-item-{$item->id}-shop-rejection",
                        $actor
                    );

                    $this->recordReduction($order, $item, $rejected, 'Shop rejected quantity', 'shop');
                }
            }

            if (count($seen) !== $order->orderItems->count()) {
                throw ValidationException::withMessages([
                    'items' => ['A decision is required for every order item.'],
                ]);
            }

            $hasPendingApproval = $order->orderItems()
                ->where('customer_decision', 'pending')
                ->exists();

            $hasAcceptedItems = $order->orderItems()
                ->where('accepted_quantity', '>', 0)
                ->exists();

            $order->update([
                'fulfillment_status' => $hasPendingApproval
                    ? 'awaiting_customer_approval'
                    : ($hasAcceptedItems ? 'accepted' : 'cancelled'),
                'status' => $hasAcceptedItems ? 'processing' : 'cancelled',
                'cancelled_at' => $hasAcceptedItems ? null : now(),
            ]);

            $order->load('user');

            if ($hasPendingApproval && $order->user) {
                $order->user->notify(new CustomerQuantityApprovalNotification($order));
            }

            if (!$hasAcceptedItems) {
                $order->update(['fulfillment_completed_at' => now()]);
            }

            return $order->fresh(['orderItems']);
        }, 3);
    }

    public function resolveCustomerDecisions(Order $order, array $decisions): Order
    {
        return DB::transaction(function () use ($order, $decisions) {
            $order = Order::with('orderItems')->lockForUpdate()->findOrFail($order->id);

            foreach ($decisions as $decision) {
                $item = $order->orderItems->firstWhere('id', $decision['order_item_id']);

                if (!$item || $item->customer_decision !== 'pending') {
                    throw ValidationException::withMessages([
                        'items' => ['An item is not awaiting customer approval.'],
                    ]);
                }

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
                } else {
                    $quantity = (int) $item->accepted_quantity;

                    if ($quantity > 0) {
                        $this->stockAdjustments->increase(
                            $item,
                            $quantity,
                            'customer_rejected_reduced_quantity',
                            "order-item-{$item->id}-customer-rejection"
                        );

                        $this->recordReduction(
                            $order,
                            $item,
                            $quantity,
                            'Customer rejected reduced quantity',
                            'customer'
                        );
                    }

                    $item->update([
                        'accepted_quantity' => 0,
                        'customer_decision' => 'rejected',
                        'customer_decided_at' => now(),
                        'fulfillment_status' => 'cancelled',
                    ]);
                }
            }

            $this->refreshOrderState($order);

            return $order->fresh(['orderItems']);
        }, 3);
    }

    public function updateShopStage(Order $order, string $stage, Admin $actor): Order
    {
        $allowed = [
            'processing' => ['accepted'],
            'packed' => ['processing'],
            'ready_for_pickup' => ['packed'],
        ];

        if (!isset($allowed[$stage])) {
            throw ValidationException::withMessages([
                'status' => ['Invalid shop fulfilment stage.'],
            ]);
        }

        return DB::transaction(function () use ($order, $stage, $allowed, $actor) {
            $order = Order::with('orderItems')->lockForUpdate()->findOrFail($order->id);

            if ($order->orderItems->contains(fn ($item) =>
                $item->customer_decision === 'pending'
            )) {
                throw ValidationException::withMessages([
                    'order' => ['Customer quantity approvals must finish before fulfilment continues.'],
                ]);
            }

            $current = $order->fulfillment_status;

            if (!in_array($current, $allowed[$stage], true)) {
                throw ValidationException::withMessages([
                    'status' => ["Order cannot move from {$current} to {$stage}."],
                ]);
            }

            $order->update(['fulfillment_status' => $stage]);

            $order->orderItems()
                ->where('accepted_quantity', '>', 0)
                ->update(['fulfillment_status' => $stage]);

            if ($stage === 'ready_for_pickup') {
                $this->deliveries->createForOrder($order->fresh(), $actor);
            }

            return $order->fresh(['orderItems', 'delivery']);
        }, 3);
    }

    public function requestShopCancellation(Order $order, OrderItem $item, int $quantity, string $reason): OrderItem {
        if ($item->order_id !== $order->id) {
            abort(404);
        }

        if ($quantity < 1 || $quantity > $item->accepted_quantity - $item->delivered_quantity) {
            throw ValidationException::withMessages([
                'quantity' => ['Cancellation quantity is invalid.'],
            ]);
        }

        $item->update([
            'shop_cancellation_quantity' => $quantity,
            'shop_cancellation_reason' => $reason,
            'shop_cancellation_status' => 'pending',
            'shop_cancellation_requested_at' => now(),
        ]);

        return $item->fresh();
    }

    public function decideShopCancellation(Order $order, OrderItem $item, bool $approve, Admin $actor, ?string $note = n): OrderItem {
        return DB::transaction(function () use ($order, $item, $approve, $actor, $note) {
            $item = OrderItem::whereKey($item->id)->lockForUpdate()->firstOrFail();

            if ($item->order_id !== $order->id || $item->shop_cancellation_status !== 'pending') {
                throw ValidationException::withMessages([
                    'cancellation' => ['No pending shop cancellation request was found.'],
                ]);
            }

            $quantity = (int) $item->shop_cancellation_quantity;

            if ($approve) {
                $this->stockAdjustments->increase(
                    $item,
                    $quantity,
                    'platform_approved_shop_cancellation',
                    "order-item-{$item->id}-shop-cancel",
                    $actor
                );

                $this->recordReduction($order, $item, $quantity, $note ?? 'Shop cancellation approved', 'shop');

                $item->decrement('accepted_quantity', $quantity);
                $item->increment('rejected_quantity', $quantity);
                $item->update([
                    'fulfillment_status' => $item->accepted_quantity > 0 ? $item->fulfillment_status : 'cancelled',
                ]);
            }

            $item->update([
                'shop_cancellation_status' => $approve ? 'approved' : 'rejected',
                'shop_cancellation_reviewed_at' => now(),
            ]);

            $this->refreshOrderState($order);

            return $item->fresh();
        }, 3);
    }

    public function sendApprovalReminders(): void
    {
        OrderItem::with('order.user')
            ->where('customer_decision', 'pending')
            ->whereNull('customer_approval_reminded_at')
            ->whereBetween('customer_approval_expires_at', [now(), now()->addHour()])
            ->chunkById(100, function ($items) {
                foreach ($items as $item) {
                    if ($item->order?->user) {
                        $item->order->user->notify(
                            new CustomerQuantityApprovalNotification($item->order, true)
                        );
                    }

                    $item->update(['customer_approval_reminded_at' => now()]);
                }
            });
    }

    public function expireCustomerApprovals(): void
    {
        OrderItem::with('order')
            ->where('customer_decision', 'pending')
            ->where('customer_approval_expires_at', '<=', now())
            ->chunkById(100, function ($items) {
                foreach ($items as $item) {
                    DB::transaction(function () use ($item) {
                        $item = OrderItem::whereKey($item->id)->lockForUpdate()->first();

                        if (!$item || $item->customer_decision !== 'pending') {
                            return;
                        }

                        $quantity = (int) $item->accepted_quantity;

                        if ($quantity > 0) {
                            $this->stockAdjustments->increase(
                                $item,
                                $quantity,
                                'customer_no_response_timeout',
                                "order-item-{$item->id}-customer-timeout"
                            );

                            $this->recordReduction(
                                $item->order,
                                $item,
                                $quantity,
                                'Customer did not respond within 12 hours',
                                'vendor'
                            );
                        }

                        $item->update([
                            'accepted_quantity' => 0,
                            'customer_decision' => 'expired',
                            'customer_decided_at' => now(),
                            'fulfillment_status' => 'cancelled',
                        ]);

                        $this->refreshOrderState($item->order);
                    });
                }
            });
    }

    private function recordReduction(Order $order, OrderItem $item, int $quantity, string $reason, string $responsibility): void {
        $amount = round((float) $item->unit_price * $quantity, 2);
            $commissionReduction = round(
            $amount * ((float) $order->commission_rate / 100),
            2
        );

        $order->decrement('commission_amount', $commissionReduction);
        $order->decrement('vendor_earning', $amount - $commissionReduction);

        $order->decrement('commission_amount', $commissionReduction);
        $order->decrement('vendor_earning', $amount - $commissionReduction);
        if ($order->payment_method === 'cod') {
            $order->decrement('cod_collectible_amount', $amount);
            return;
        }

        $allocation = PaymentAllocation::where('order_id', $order->id)->first();

        $payment = $allocation
            ? Payment::find($allocation->payment_id)
            : Payment::where('checkout_group_id', $order->checkout_group_id)
                ->where('status', 'successful')
                ->first();

        if (!$payment) {
            throw ValidationException::withMessages([
                'payment' => ['A successful payment record could not be found for this refund.'],
            ]);
        }

        PaymentRefund::create([
            'payment_id' => $payment->id,
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'amount' => $amount,
            'reason' => $reason,
            'recipient' => 'customer',
            'destination' => $order->payment_method,
            'responsibility' => $responsibility,
            'status' => 'pending',
            'requested_at' => now(),
        ]);
    }

    private function refreshOrderState(Order $order): void
    {
        $items = $order->orderItems()->get();

        $pending = $items->contains(fn ($item) => $item->customer_decision === 'pending');
        $accepted = $items->sum('accepted_quantity');

        $order->update([
            'fulfillment_status' => $pending
                ? 'awaiting_customer_approval'
                : ($accepted > 0 ? 'accepted' : 'cancelled'),
            'status' => $accepted > 0 ? 'processing' : 'cancelled',
            'cancelled_at' => $accepted > 0 ? null : now(),
            'fulfillment_completed_at' => $accepted > 0 ? null : now(),
        ]);
    }
}