<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentRefund;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Notifications\OrderReturnStatusNotification;

class OrderReturnService
{
    public function __construct(
        private StockAdjustmentService $stockAdjustments
    ) {}

    public function request(
        Order $order,
        int $customerId,
        string $reason,
        ?string $note,
        array $items
    ): OrderReturn {
        $return = DB::transaction(function () use (
            $order,
            $customerId,
            $reason,
            $note,
            $items
        ) {
            $order = Order::with(['orderItems', 'shop.owner'])
                ->whereKey($order->id)
                ->where('user_id', $customerId)
                ->lockForUpdate()
                ->firstOrFail();

            $days = (int) config('marketplace.return_window_days', 7);

            if (
                $order->status !== 'delivered' ||
                !$order->delivered_at ||
                $order->delivered_at->copy()->addDays($days)->isPast()
            ) {
                throw ValidationException::withMessages([
                    'order' => [
                        'The return window has expired or the order is not delivered.',
                    ],
                ]);
            }

            if (!in_array($reason, [
                'damaged',
                'incorrect',
                'defective',
                'change_of_mind',
            ], true)) {
                throw ValidationException::withMessages([
                    'reason' => ['Select a valid return reason.'],
                ]);
            }

            if (
                $reason === 'change_of_mind' &&
                !config('marketplace.allow_change_of_mind_returns', false)
            ) {
                throw ValidationException::withMessages([
                    'reason' => [
                        'Change-of-mind returns are not enabled.',
                    ],
                ]);
            }

            $seen = [];

            foreach ($items as $row) {
                $id = (int) $row['order_item_id'];

                if (isset($seen[$id])) {
                    throw ValidationException::withMessages([
                        'items' => [
                            'An order item cannot appear more than once.',
                        ],
                    ]);
                }

                $seen[$id] = true;
            }

            $return = OrderReturn::create([
                'order_id' => $order->id,
                'customer_id' => $customerId,
                'reason' => $reason,
                'customer_note' => $note,
                'status' => 'pending_shop_response',
            ]);

            foreach ($items as $row) {
                $item = $order->orderItems->firstWhere(
                    'id',
                    (int) $row['order_item_id']
                );

                if (!$item) {
                    throw ValidationException::withMessages([
                        'items' => [
                            'An item does not belong to this order.',
                        ],
                    ]);
                }

                $alreadyRequested = OrderReturnItem::where(
                    'order_item_id',
                    $item->id
                )
                    ->whereHas('orderReturn', function ($query) {
                        $query->whereIn('status', [
                            'pending_shop_response',
                            'awaiting_platform_decision',
                            'disputed',
                            'collection_pending',
                            'collected',
                        ]);
                    })
                    ->sum('requested_quantity');

                $available = max(
                    0,
                    (int) $item->delivered_quantity
                    - (int) $item->returned_quantity
                    - (int) $alreadyRequested
                );

                $quantity = (int) $row['quantity'];

                if ($quantity < 1 || $quantity > $available) {
                    throw ValidationException::withMessages([
                        'items' => [
                            "The return quantity for {$item->product_name} is invalid.",
                        ],
                    ]);
                }

                $return->items()->create([
                    'order_item_id' => $item->id,
                    'requested_quantity' => $quantity,
                    'approved_quantity' => 0,
                    'received_quantity' => 0,
                    'restocked_quantity' => 0,
                ]);
            }

            return $return->load([
                'items.orderItem',
                'photos',
                'order',
            ]);
        }, 3);
        // Notification is deliberately outside the transaction.

        return $return;
    }

    public function createDeliveryFailureReturn(
        Order $order,
        ?string $responsibility
    ): OrderReturn {
        return DB::transaction(function () use ($order, $responsibility) {
            $order = Order::with('orderItems')
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            $existing = OrderReturn::where('order_id', $order->id)
                ->where('reason', 'delivery_failed')
                ->whereNotIn('status', ['rejected'])
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return $existing->load('items.orderItem');
            }

            $return = OrderReturn::create([
                'order_id' => $order->id,
                'customer_id' => $order->user_id,
                'reason' => 'delivery_failed',
                'customer_note' => 'Undelivered quantities returned to the shop.',
                'status' => 'collected',
                'platform_decision' => 'approved',
                'responsibility' => $responsibility,
                'decided_at' => now(),
                'collected_at' => now(),
            ]);

            foreach ($order->orderItems as $item) {
                $quantity = (int) $item->delivery_failure_quantity;

                if ($quantity < 1) {
                    $quantity = max(
                        0,
                        (int) $item->accepted_quantity
                        - (int) $item->delivered_quantity
                    );
                }

                if ($quantity < 1) {
                    continue;
                }

                $return->items()->create([
                    'order_item_id' => $item->id,
                    'requested_quantity' => $quantity,
                    'approved_quantity' => $quantity,
                    'received_quantity' => 0,
                    'restocked_quantity' => 0,
                    'responsibility' =>
                        $item->delivery_failure_responsibility
                        ?? $responsibility,
                ]);
            }

            if (!$return->items()->exists()) {
                $hasDeliveredItems = $order->orderItems()
                    ->where('delivered_quantity', '>', 0)
                    ->exists();

                $order->update([
                    'status' => $hasDeliveredItems
                        ? 'delivered'
                        : (
                            $order->payment_status === 'paid'
                                ? 'returned'
                                : 'cancelled'
                        ),
                    'fulfillment_status' => $hasDeliveredItems
                        ? 'delivered'
                        : 'cancelled',
                    'fulfillment_completed_at' => now(),
                ]);
            }

            return $return->load('items.orderItem');
        }, 3);
    }

    public function shopRespond(
        OrderReturn $return,
        string $response,
        string $note
    ): OrderReturn {
        if (!in_array($response, ['accept', 'dispute'], true)) {
            throw ValidationException::withMessages([
                'response' => ['The shop response must be accept or dispute.'],
            ]);
        }

        return DB::transaction(function () use (
            $return,
            $response,
            $note
        ) {
            $return = OrderReturn::whereKey($return->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($return->status !== 'pending_shop_response') {
                throw ValidationException::withMessages([
                    'return' => [
                        'This return is no longer awaiting a shop response.',
                    ],
                ]);
            }

            $return->update([
                'shop_response' => $note,
                'shop_responded_at' => now(),
                'status' => $response === 'accept'
                    ? 'awaiting_platform_decision'
                    : 'disputed',
            ]);
            $returnId = $return->id;

            DB::afterCommit(function () use ($returnId) {
                $this->notifyCustomerOfStatus($returnId);
            });
            return $return->fresh(['items.orderItem']);
        }, 3);
    }

    
    public function platformDecide(
        OrderReturn $return,
        bool $approve,
        Admin $actor,
        ?string $note,
        ?string $responsibility,
        array $items = []
    ): OrderReturn {
        return DB::transaction(function () use (
            $return,
            $approve,
            $actor,
            $note,
            $responsibility,
            $items
        ) {
            $return = OrderReturn::with('items')
                ->whereKey($return->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (!in_array($return->status, [
                'awaiting_platform_decision',
                'disputed',
            ], true)) {
                throw ValidationException::withMessages([
                    'return' => [
                        'This return is not awaiting a platform decision.',
                    ],
                ]);
            }

            if ($approve) {
                if (!$responsibility) {
                    throw ValidationException::withMessages([
                        'responsibility' => [
                            'Responsibility is required for an approved return.',
                        ],
                    ]);
                }

                $seen = [];

                foreach ($items as $row) {
                    $id = (int) $row['return_item_id'];

                    if (isset($seen[$id])) {
                        throw ValidationException::withMessages([
                            'items' => [
                                'A return item cannot appear more than once.',
                            ],
                        ]);
                    }

                    $seen[$id] = true;
                }

                if (count($seen) !== $return->items->count()) {
                    throw ValidationException::withMessages([
                        'items' => [
                            'An approval quantity is required for every return item.',
                        ],
                    ]);
                }

                $totalApproved = 0;

                foreach ($items as $row) {
                    $item = $return->items->firstWhere(
                        'id',
                        (int) $row['return_item_id']
                    );

                    if (!$item) {
                        throw ValidationException::withMessages([
                            'items' => [
                                'An item does not belong to this return.',
                            ],
                        ]);
                    }

                    $quantity = (int) $row['approved_quantity'];

                    if (
                        $quantity < 0 ||
                        $quantity > (int) $item->requested_quantity
                    ) {
                        throw ValidationException::withMessages([
                            'items' => [
                                'An approved quantity cannot exceed its requested quantity.',
                            ],
                        ]);
                    }

                    $item->update([
                        'approved_quantity' => $quantity,
                        'responsibility' => $responsibility,
                    ]);

                    $totalApproved += $quantity;
                }

                if ($totalApproved < 1) {
                    throw ValidationException::withMessages([
                        'items' => [
                            'At least one item quantity must be approved.',
                        ],
                    ]);
                }
            }

            $return->update([
                'platform_decision' => $approve ? 'approved' : 'rejected',
                'platform_note' => $note,
                'decided_by_admin_id' => $actor->id,
                'decided_at' => now(),
                'responsibility' => $approve ? $responsibility : null,
                'status' => $approve
                    ? 'collection_pending'
                    : 'rejected',
            ]);
            $returnId = $return->id;

            DB::afterCommit(function () use ($returnId) {
                $this->notifyCustomerOfStatus($returnId);
            });
            return $return->fresh(['items.orderItem']);
        }, 3);
    }


    public function markCollected(OrderReturn $return): OrderReturn
    {
        return DB::transaction(function () use ($return) {
            $return = OrderReturn::whereKey($return->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($return->status !== 'collection_pending') {
                throw ValidationException::withMessages([
                    'return' => [
                        'This return is not awaiting collection.',
                    ],
                ]);
            }

            $return->update([
                'status' => 'collected',
                'collected_at' => now(),
            ]);

            return $return->fresh();
        }, 3);
    }

    
    public function inspect(
        OrderReturn $return,
        array $inspectionItems,
        Admin $actor
    ): OrderReturn {
        return DB::transaction(function () use (
            $return,
            $inspectionItems,
            $actor
        ) {
            // Consistent lock order: Order -> Return -> Return Items -> Order Items.
            $order = Order::whereKey($return->order_id)
                ->lockForUpdate()
                ->firstOrFail();

            $return = OrderReturn::whereKey($return->id)
                ->where('order_id', $order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($return->status !== 'collected') {
                throw ValidationException::withMessages([
                    'return' => [
                        'The parcel must be collected before inspection.',
                    ],
                ]);
            }

            // Lock and reload return items before validating or processing them.
            $returnItems = OrderReturnItem::where('order_return_id', $return->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($returnItems->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => ['This return has no items to inspect.'],
                ]);
            }

            $inspectionById = [];

            foreach ($inspectionItems as $row) {
                $id = (int) $row['return_item_id'];

                if (isset($inspectionById[$id])) {
                    throw ValidationException::withMessages([
                        'items' => [
                            'A return item cannot be inspected twice.',
                        ],
                    ]);
                }

                $inspectionById[$id] = $row;
            }

            if (count($inspectionById) !== $returnItems->count()) {
                throw ValidationException::withMessages([
                    'items' => [
                        'Every return item must be inspected.',
                    ],
                ]);
            }

            // Lock all associated order items in a consistent ID order.
            $orderItems = OrderItem::where('order_id', $order->id)
                ->whereIn('id', $returnItems->pluck('order_item_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($orderItems->count() !== $returnItems->count()) {
                throw ValidationException::withMessages([
                    'items' => [
                        'One or more return items are no longer valid.',
                    ],
                ]);
            }

            $payment = null;

            // Online orders must have successful payment before inspection.
            if (
                $order->payment_method === 'online' &&
                $order->payment_status !== 'paid'
            ) {
                throw ValidationException::withMessages([
                    'payment' => [
                        'An online order must be paid before return inspection.',
                    ],
                ]);
            }

            // Normal COD returns are possible only after COD collection.
            // Delivery-failure COD returns are different because the
            // undelivered amount was never collected.
            if (
                $order->payment_method === 'cod' &&
                $return->reason !== 'delivery_failed' &&
                $order->payment_status !== 'paid'
            ) {
                throw ValidationException::withMessages([
                    'payment' => [
                        'COD payment must be collected before processing a customer return.',
                    ],
                ]);
            }

            if ($order->payment_method === 'online') {
                $allocation = PaymentAllocation::where(
                    'order_id',
                    $order->id
                )->first();

                $payment = $allocation
                    ? Payment::find($allocation->payment_id)
                    : Payment::where(
                        'checkout_group_id',
                        $order->checkout_group_id
                    )
                        ->where('status', 'successful')
                        ->first();

                if (!$payment || $payment->status !== 'successful') {
                    throw ValidationException::withMessages([
                        'payment' => [
                            'The original successful payment could not be found.',
                        ],
                    ]);
                }
            }

            $refundTotal = 0;

            foreach ($returnItems as $returnItem) {
                $row = $inspectionById[$returnItem->id] ?? null;

                if (!$row) {
                    throw ValidationException::withMessages([
                        'items' => [
                            'An item does not belong to this return.',
                        ],
                    ]);
                }

                $received = (int) $row['received_quantity'];
                $condition = $row['condition'];

                if (
                    $received < 0 ||
                    $received > (int) $returnItem->approved_quantity ||
                    !in_array($condition, [
                        'resalable',
                        'damaged',
                        'incomplete',
                    ], true)
                ) {
                    throw ValidationException::withMessages([
                        'items' => [
                            'The inspection details are invalid.',
                        ],
                    ]);
                }

                $item = $orderItems->get($returnItem->order_item_id);

                if (!$item) {
                    throw ValidationException::withMessages([
                        'items' => [
                            'The associated order item could not be found.',
                        ],
                    ]);
                }

                $reference = "return-{$return->id}-item-{$returnItem->id}";

                // Do not allow inventory to be restored twice.
                $existingAdjustment = DB::table('stock_adjustments')
                    ->where('reference_key', $reference)
                    ->exists();

                $restocked = 0;

                if (
                    $condition === 'resalable' &&
                    $received > 0 &&
                    !$existingAdjustment
                ) {
                    $this->stockAdjustments->increase(
                        $item,
                        $received,
                        'approved_return_resalable',
                        $reference,
                        $actor
                    );

                    $restocked = $received;
                } elseif ($existingAdjustment) {
                    $restocked = (int) $returnItem->restocked_quantity;
                }

                if ($return->reason !== 'delivery_failed') {
                    $item->update([
                        'returned_quantity' =>
                            (int) $item->returned_quantity + $received,
                    ]);
                }

                $refund = round(
                    (float) $item->unit_price * $received,
                    2
                );

                $returnItem->update([
                    'received_quantity' => $received,
                    'inspection_condition' => $condition,
                    'restocked_quantity' => $restocked,
                    'refund_amount' => $refund,
                ]);

                $responsibility = $returnItem->responsibility
                    ?? $return->responsibility
                    ?? 'platform';

                /*
                * COD delivery-failure quantities were never collected.
                * Do not create a COD refund for those quantities.
                *
                * Online orders were already paid, so their undelivered
                * quantities may require a refund.
                */
                $isUnpaidCodDeliveryFailure =
                    $return->reason === 'delivery_failed' &&
                    $order->payment_method === 'cod';

                $canCreateRefund = $order->payment_method === 'cod'
                    ? $order->payment_status === 'paid'
                    : $payment !== null;

                if (
                    $refund > 0 &&
                    $canCreateRefund &&
                    !$isUnpaidCodDeliveryFailure
                ) {
                    $existingRefund = PaymentRefund::where(
                        'reference_key',
                        $reference
                    )->first();

                    if (!$existingRefund) {
                        PaymentRefund::create([
                            'payment_id' => $payment?->id,
                            'order_id' => $order->id,
                            'order_item_id' => $item->id,
                            'responsibility' => $responsibility,
                            'reference_key' => $reference,
                            'amount' => $refund,
                            'reason' => 'Approved return after inspection',
                            'recipient' => 'customer',
                            'destination' => $order->payment_method === 'cod'
                                ? 'manual_cod'
                                : $payment->payment_method,
                            'status' => 'pending',
                            'requested_at' => now(),
                        ]);
                    }

                    $refundTotal += $refund;
                }

                /*
                * Vendor earnings must exclude undelivered quantities,
                * regardless of who was responsible for delivery failure.
                *
                * For normal customer returns, vendor earnings are reversed
                * only when the shop is responsible.
                */
                $vendorAdjustmentQuantity = 0;

                if ($return->reason === 'delivery_failed') {
                    $vendorAdjustmentQuantity =
                        (int) $returnItem->approved_quantity;
                } elseif ($responsibility === 'shop') {
                    $vendorAdjustmentQuantity = $received;
                }

                if ($vendorAdjustmentQuantity > 0) {
                    app(OrderSettlementService::class)
                        ->reverseVendorEarningForReturn(
                            $order,
                            $item,
                            $vendorAdjustmentQuantity,
                            $reference,
                            $responsibility,
                            $return->reason === 'delivery_failed'
                                ? 'Undelivered quantity - delivery failure'
                                : 'Approved shop-responsible return'
                        );
                }
            }

            $return->update([
                'status' => 'completed',
                'inspected_at' => now(),
                'inspection_condition' => 'completed',
                'refund_amount' => $refundTotal,
                'refund_status' => $refundTotal > 0
                    ? 'pending'
                    : 'not_requested',
            ]);

            if ($return->reason === 'delivery_failed') {
                $hasDeliveredItems = $order->orderItems()
                    ->where('delivered_quantity', '>', 0)
                    ->exists();

                $order->update([
                    'status' => $hasDeliveredItems
                        ? 'delivered'
                        : (
                            $order->payment_status === 'paid'
                                ? 'returned'
                                : 'cancelled'
                        ),
                    'fulfillment_status' => $hasDeliveredItems
                        ? 'delivered'
                        : 'cancelled',
                    'fulfillment_completed_at' => now(),
                ]);

                if (
                    $hasDeliveredItems &&
                    $order->payment_status === 'paid'
                ) {
                    app(OrderSettlementService::class)->settleOrder(
                        $order->fresh()
                    );
                }
            }

            $returnId = $return->id;

            DB::afterCommit(function () use ($returnId) {
                $this->notifyCustomerOfStatus($returnId);
            });

            return $return->fresh([
                'items.orderItem',
                'order',
            ]);
        }, 3);
    }

    private function notifyCustomerOfStatus(int $returnId): void
    {
        $return = OrderReturn::with('order.user')->find($returnId);

        $return?->order?->user?->notify(
            new OrderReturnStatusNotification($return)
        );
    }
}
