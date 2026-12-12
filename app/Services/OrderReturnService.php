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
use App\Notifications\OrderReturnRequestedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderReturnService
{
    public function __construct(
        private StockAdjustmentService $stockAdjustments
    ) {}

    public function request(Order $order, int $customerId, string $reason, ?string $note, array $items): OrderReturn {
        return DB::transaction(function () use ($order, $customerId, $reason, $note, $items) {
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
                    'order' => ['The return window for this order has expired or the order is not delivered.'],
                ]);
            }

            $allowedReasons = ['damaged', 'incorrect', 'defective', 'change_of_mind'];

            if (!in_array($reason, $allowedReasons, true)) {
                throw ValidationException::withMessages([
                    'reason' => ['Select a valid return reason.'],
                ]);
            }

            if (
                $reason === 'change_of_mind' &&
                !config('marketplace.allow_change_of_mind_returns', false)
            ) {
                throw ValidationException::withMessages([
                    'reason' => ['Change-of-mind returns are not enabled.'],
                ]);
            }

            $return = OrderReturn::create([
                'order_id' => $order->id,
                'customer_id' => $customerId,
                'reason' => $reason,
                'customer_note' => $note,
                'status' => 'pending_shop_response',
            ]);

            foreach ($items as $row) {
                $item = $order->orderItems->firstWhere('id', $row['order_item_id']);

                if (!$item) {
                    throw ValidationException::withMessages([
                        'items' => ['An item does not belong to this order.'],
                    ]);
                }
                $alreadyRequested = OrderReturnItem::where('order_item_id', $item->id)
                ->whereHas('orderReturn', fn ($query) => $query->whereIn('status', [
                    'pending_shop_response',
                    'awaiting_platform_decision',
                    'disputed',
                    'collection_pending',
                    'collected',
                ]))
                ->sum('requested_quantity');
                $available = $item->delivered_quantity
                    - $item->returned_quantity
                    - $alreadyRequested;

                $quantity = (int) $row['quantity'];

                if ($quantity < 1 || $quantity > $available) {
                    throw ValidationException::withMessages([
                        'items' => ["The requested return quantity for {$item->product_name} is invalid."],
                    ]);
                }

                $return->items()->create([
                    'order_item_id' => $item->id,
                    'requested_quantity' => $quantity,
                ]);
            }

            $order->shop?->owner?->notify(
                new OrderReturnRequestedNotification($return)
            );

            return $return->load(['items.orderItem', 'photos']);
        }, 3);
    }

    public function shopRespond(OrderReturn $return, string $response, string $note): OrderReturn {
        if (!in_array($response, ['accept', 'dispute'], true)) {
            throw ValidationException::withMessages([
                'response' => ['The shop response must be accept or dispute.'],
            ]);
        }

        if ($return->status !== 'pending_shop_response') {
            throw ValidationException::withMessages([
                'return' => ['This return is no longer awaiting a shop response.'],
            ]);
        }

        $return->update([
            'shop_response' => $note,
            'shop_responded_at' => now(),
            'status' => $response === 'accept'
                ? 'awaiting_platform_decision'
                : 'disputed',
        ]);

        return $return->fresh(['items.orderItem']);
    }

    public function platformDecide(OrderReturn $return, bool $approve, Admin $actor, ?string $note, ?string $responsibility): OrderReturn {
        if (!in_array($return->status, ['awaiting_platform_decision', 'disputed'], true)) {
            throw ValidationException::withMessages([
                'return' => ['This return is not awaiting a platform decision.'],
            ]);
        }
        if ($approve) {
        $return->items()->update([
            'approved_quantity' => DB::raw('requested_quantity'),
        ]);
    }
        $return->update([
            'platform_decision' => $approve ? 'approved' : 'rejected',
            'platform_note' => $note,
            'decided_by_admin_id' => $actor->id,
            'decided_at' => now(),
            'responsibility' => $responsibility,
            'status' => $approve ? 'collection_pending' : 'rejected',
        ]);

        return $return->fresh(['items.orderItem']);
    }

    public function markCollected(OrderReturn $return): OrderReturn
    {
        if ($return->status !== 'collection_pending') {
            throw ValidationException::withMessages([
                'return' => ['This return is not awaiting collection.'],
            ]);
        }

        $return->update([
            'status' => 'collected',
            'collected_at' => now(),
        ]);

        return $return->fresh();
    }

    public function inspect(OrderReturn $return, array $inspectionItems, Admin $actor): OrderReturn {
        return DB::transaction(function () use ($return, $inspectionItems, $actor) {
            $return = OrderReturn::with(['items.orderItem', 'order'])
                ->whereKey($return->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($return->status !== 'collected') {
                throw ValidationException::withMessages([
                    'return' => ['The parcel must be collected before inspection.'],
                ]);
            }

            $refundTotal = 0;

            foreach ($inspectionItems as $row) {
                $returnItem = $return->items->firstWhere('id', $row['return_item_id']);

                if (!$returnItem) {
                    throw ValidationException::withMessages([
                        'items' => ['An item does not belong to this return request.'],
                    ]);
                }

                $received = (int) $row['received_quantity'];
                $condition = $row['condition'];

                if (
                    $received < 0 ||
                    $received > $returnItem->approved_quantity ||
                    !in_array($condition, ['resalable', 'damaged', 'incomplete'], true)
                ) {
                    throw ValidationException::withMessages([
                        'items' => ['The inspection details are invalid.'],
                    ]);
                }

                $item = $returnItem->orderItem;
                $refund = round((float) $item->unit_price * $received, 2);
                $restocked = 0;

                if ($condition === 'resalable' && $received > 0) {
                    $this->stockAdjustments->increase(
                        $item,
                        $received,
                        'approved_customer_return_resalable',
                        "return-{$return->id}-item-{$returnItem->id}",
                        $actor
                    );

                    $restocked = $received;
                }

                $returnItem->update([
                    'received_quantity' => $received,
                    'inspection_condition' => $condition,
                    'restocked_quantity' => $restocked,
                    'refund_amount' => $refund,
                ]);

                $item->increment('returned_quantity', $received);
                $refundTotal += $refund;
            }

            if ($refundTotal > 0) {
                $allocation = PaymentAllocation::where('order_id', $return->order_id)->first();

                $payment = $allocation
                    ? Payment::find($allocation->payment_id)
                    : Payment::where('checkout_group_id', $return->order->checkout_group_id)
                        ->where('status', 'successful')
                        ->first();

                if (!$payment) {
                    throw ValidationException::withMessages([
                        'payment' => ['The original payment record could not be found.'],
                    ]);
                }

                PaymentRefund::create([
                    'payment_id' => $payment->id,
                    'order_id' => $return->order_id,
                    'amount' => $refundTotal,
                    'reason' => 'Approved customer return after inspection',
                    'recipient' => 'customer',
                    'destination' => $return->order->payment_method,
                    'responsibility' => $return->responsibility,
                    'status' => 'pending',
                    'requested_at' => now(),
                ]);
            }

            $return->update([
                'status' => 'completed',
                'inspected_at' => now(),
                'inspection_condition' => 'completed',
                'refund_amount' => $refundTotal,
                'refund_status' => $refundTotal > 0 ? 'pending' : 'not_requested',
            ]);

            return $return->fresh(['items.orderItem']);
        }, 3);
    }
}