<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\Delivery;
use App\Models\DeliveryEvent;
use App\Models\DeliveryAttempt;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Notifications\DeliveryStatusNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DeliveryService
{
    public function createForOrder(Order $order, Admin $actor): Delivery
    {
        $delivery = Delivery::firstOrCreate(
            ['order_id' => $order->id],
            [
                'delivery_number' => 'DLV-' . strtoupper(Str::random(10)),
                'status' => 'ready_for_pickup',
            ]
        );

        if ($delivery->wasRecentlyCreated) {
            $this->event(
                $delivery,
                null,
                'ready_for_pickup',
                $actor,
                'Delivery record created.'
            );
        }

        return $delivery;
    }

    public function updateStatus(
        Delivery $delivery,
        string $status,
        Admin $actor
    ): Delivery {
        $result = DB::transaction(function () use (
            $delivery,
            $status,
            $actor
        ) {
            $delivery = Delivery::whereKey($delivery->id)
                ->lockForUpdate()
                ->firstOrFail();

            $transitions = [
                'ready_for_pickup' => ['assigned'],
                'assigned' => ['picked_up'],
                'picked_up' => ['in_transit'],
                'in_transit' => ['out_for_delivery'],
            ];

            if (!in_array($status, $transitions[$delivery->status] ?? [], true)) {
                throw ValidationException::withMessages([
                    'status' => ['This delivery status transition is not allowed.'],
                ]);
            }

            $old = $delivery->status;
            $data = ['status' => $status];
            $otp = null;

            if ($status === 'assigned') {
                $data['assigned_admin_id'] = $actor->id;
                $data['assigned_at'] = now();
            }

            if ($status === 'picked_up') {
                $data['picked_up_at'] = now();
            }

            if ($status === 'out_for_delivery') {
                $otp = (string) random_int(100000, 999999);

                $data['otp_hash'] = Hash::make($otp);
                $data['otp_expires_at'] = now()->addMinutes(30);
                $data['otp_attempts'] = 0;
                $data['otp_sent_at'] = now();
            }

            $delivery->update($data);

            $order = Order::whereKey($delivery->order_id)
                ->lockForUpdate()
                ->firstOrFail();

            $order->update([
                'fulfillment_status' => $status,
            ]);

            $order->orderItems()
                ->where('accepted_quantity', '>', 0)
                ->update([
                    'fulfillment_status' => $status,
                ]);

            $this->event($delivery, $old, $status, $actor);

            return [
                'delivery' => $delivery->fresh(['events', 'order']),
                'otp' => $otp,
            ];
        }, 3);

        if ($result['otp']) {
            $result['delivery']->order->user?->notify(
                new DeliveryStatusNotification(
                    $result['delivery'],
                    $result['otp']
                )
            );
        }

        return $result['delivery'];
    }

   
    public function verifyOtp(
        Delivery $delivery,
        string $otp,
        array $items,
        Admin $actor
    ): Delivery {
        $result = DB::transaction(function () use (
            $delivery,
            $otp,
            $items,
            $actor
        ) {
            $delivery = Delivery::whereKey($delivery->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $delivery->status !== 'out_for_delivery' ||
                !$delivery->otp_hash ||
                !$delivery->otp_expires_at ||
                $delivery->otp_expires_at->isPast()
            ) {
                throw ValidationException::withMessages([
                    'otp' => ['The delivery OTP is missing or expired.'],
                ]);
            }

            if ($delivery->otp_attempts >= 5) {
                throw ValidationException::withMessages([
                    'otp' => ['The OTP attempt limit has been reached.'],
                ]);
            }

            if (!Hash::check($otp, $delivery->otp_hash)) {
                $delivery->increment('otp_attempts');

                return ['invalid_otp' => true];
            }

            $order = Order::with(['orderItems', 'user'])
                ->whereKey($delivery->order_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($order->orderItems->contains(
                fn ($item) => $item->customer_decision === 'pending'
            )) {
                throw ValidationException::withMessages([
                    'order' => ['Customer quantity decisions are still pending.'],
                ]);
            }

            $seen = [];
            $totalDelivered = 0;
            $totalFailed = 0;
            $failedValue = 0;

            foreach ($items as $row) {
                $item = $order->orderItems->firstWhere(
                    'id',
                    $row['order_item_id']
                );

                if (!$item || isset($seen[$item->id])) {
                    throw ValidationException::withMessages([
                        'items' => ['An order item is invalid or duplicated.'],
                    ]);
                }

                $seen[$item->id] = true;

                $accepted = (int) $item->accepted_quantity;
                $delivered = (int) $row['delivered_quantity'];

                if (
                    $delivered < 0 ||
                    $delivered > $accepted ||
                    $item->delivered_quantity > 0
                ) {
                    throw ValidationException::withMessages([
                        'items' => ['A delivered quantity is invalid.'],
                    ]);
                }

                $failed = $accepted - $delivered;

                if ($failed > 0) {
                    if (
                        empty($row['failure_reason']) ||
                        empty($row['responsibility']) ||
                        !in_array($row['responsibility'], [
                            'shop',
                            'customer',
                            'platform',
                            'delivery_provider',
                        ], true)
                    ) {
                        throw ValidationException::withMessages([
                            'items' => [
                                'Failure reason and responsibility are required for undelivered quantities.',
                            ],
                        ]);
                    }
                }

                $item->update([
                    'delivered_quantity' => $delivered,
                    'delivery_failure_quantity' => $failed,
                    'delivery_failure_reason' => $failed > 0
                        ? $row['failure_reason']
                        : null,
                    'delivery_failure_responsibility' => $failed > 0
                        ? $row['responsibility']
                        : null,
                    'delivery_failure_status' => $failed > 0
                        ? 'return_pending'
                        : 'none',
                    'fulfillment_status' => $failed > 0
                        ? ($delivered > 0 ? 'partially_delivered' : 'return_pending')
                        : 'delivered',
                ]);

                $totalDelivered += $delivered;
                $totalFailed += $failed;
                $failedValue += $failed * (float) $item->unit_price;
            }

            if (count($seen) !== $order->orderItems->count()) {
                throw ValidationException::withMessages([
                    'items' => ['A delivery quantity is required for every order item.'],
                ]);
            }

            if ($totalDelivered < 1) {
                throw ValidationException::withMessages([
                    'items' => ['At least one item quantity must be delivered.'],
                ]);
            }

            $oldStatus = $delivery->status;

            $newDeliveryStatus = $totalFailed > 0
                ? 'returning_to_shop'
                : 'delivered';

            $delivery->update([
                'status' => $newDeliveryStatus,
                'delivered_at' => now(),
                'otp_hash' => null,
                'otp_expires_at' => null,
            ]);

            $this->event(
                $delivery,
                $oldStatus,
                $newDeliveryStatus,
                $actor,
                $totalFailed > 0
                    ? 'Partial delivery confirmed. Remaining quantities must return to the shop.'
                    : 'Delivery OTP verified.'
            );

            if ($order->payment_method === 'cod') {
                $codAmount = max(
                    0,
                    round(
                        (float) $order->cod_collectible_amount - $failedValue,
                        2
                    )
                );

                $order->update([
                    'cod_collectible_amount' => $codAmount,
                ]);

                if ($codAmount > 0) {
                    $payment = Payment::firstOrCreate(
                        [
                            'transaction_code' => 'COD-' . $order->order_number,
                            'payment_method' => 'cod',
                        ],
                        [
                            'order_id' => $order->id,
                            'checkout_group_id' => $order->checkout_group_id,
                            'amount' => $codAmount,
                            'status' => 'successful',
                            'raw_response' => [
                                'confirmed_at_delivery' => true,
                            ],
                        ]
                    );

                    PaymentAllocation::firstOrCreate(
                        [
                            'payment_id' => $payment->id,
                            'order_id' => $order->id,
                        ],
                        [
                            'amount' => $payment->amount,
                        ]
                    );

                    $order->update([
                        'payment_status' => 'paid',
                    ]);
                }
            }

            if ($totalFailed > 0) {
                $order->update([
                    'status' => 'processing',
                    'fulfillment_status' => 'return_pending',
                    'delivered_at' => now(),
                    'customer_received_at' => now(),
                    'fulfillment_completed_at' => null,
                ]);
            } else {
                $order->update([
                    'status' => 'delivered',
                    'fulfillment_status' => 'delivered',
                    'delivered_at' => now(),
                    'customer_received_at' => now(),
                    'fulfillment_completed_at' => now(),
                ]);

                app(OrderSettlementService::class)->settleOrder(
                    $order->fresh()
                );
            }

            return [
                'delivery' => $delivery->fresh(['events', 'order']),
                'user' => $order->user,
            ];
        }, 3);

        if (!empty($result['invalid_otp'])) {
            throw ValidationException::withMessages([
                'otp' => ['The delivery OTP is incorrect.'],
            ]);
        }
        $result['user']?->notify(
            new DeliveryStatusNotification($result['delivery'])
        );

        return $result['delivery'];
    }


    public function recordFailedAttempt(
        Delivery $delivery,
        string $reason,
        string $responsibility,
        Admin $actor,
        ?string $evidencePath = null
    ): Delivery {
        $result = DB::transaction(function () use (
            $delivery,
            $reason,
            $responsibility,
            $actor,
            $evidencePath
        ) {
            $delivery = Delivery::whereKey($delivery->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (!in_array($delivery->status, [
                'out_for_delivery',
                'in_transit',
            ], true)) {
                throw ValidationException::withMessages([
                    'delivery' => ['A delivery attempt cannot be recorded at this stage.'],
                ]);
            }

            if (!in_array($responsibility, [
                'shop',
                'customer',
                'platform',
                'delivery_provider',
            ], true)) {
                throw ValidationException::withMessages([
                    'responsibility' => ['Invalid delivery responsibility.'],
                ]);
            }

            $attemptNumber = $delivery->attempts()->count() + 1;

            if ($attemptNumber > 2) {
                throw ValidationException::withMessages([
                    'delivery' => ['The maximum number of delivery attempts has been reached.'],
                ]);
            }

            $delivery->attempts()->create([
                'attempt_number' => $attemptNumber,
                'status' => 'failed',
                'failure_reason' => $reason,
                'responsibility' => $responsibility,
                'evidence_path' => $evidencePath,
                'actor_type' => get_class($actor),
                'actor_id' => $actor->id,
                'attempted_at' => now(),
            ]);

            $old = $delivery->status;
            $otp = null;

            if ($attemptNumber === 1) {
                $new = 'out_for_delivery';

                $otp = (string) random_int(100000, 999999);

                $delivery->update([
                    'status' => $new,
                    'failure_reason' => $reason,
                    'otp_hash' => Hash::make($otp),
                    'otp_expires_at' => now()->addMinutes(30),
                    'otp_attempts' => 0,
                    'otp_sent_at' => now(),
                ]);
            } else {
                $new = 'returning_to_shop';

                $delivery->update([
                    'status' => $new,
                    'failure_reason' => $reason,
                    'otp_hash' => null,
                    'otp_expires_at' => null,
                ]);

                Order::whereKey($delivery->order_id)->update([
                    'fulfillment_status' => 'return_pending',
                ]);
            }

            $this->event($delivery, $old, $new, $actor, $reason);

            return [
                'delivery' => $delivery->fresh(['attempts', 'events', 'order']),
                'otp' => $otp,
            ];
        }, 3);

        $result['delivery']->order->user?->notify(
            new DeliveryStatusNotification(
                $result['delivery'],
                $result['otp']
            )
        );

        return $result['delivery'];
    }

    /**
     * Call this only after the parcel physically reaches the shop.
     */
   
    public function confirmReturnedToShop(
        Delivery $delivery,
        Admin $actor
    ): Delivery {
        $result = DB::transaction(function () use ($delivery, $actor) {
            $delivery = Delivery::whereKey($delivery->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($delivery->status !== 'returning_to_shop') {
                throw ValidationException::withMessages([
                    'delivery' => [
                        'This parcel is not returning to the shop.',
                    ],
                ]);
            }

            $attempt = DeliveryAttempt::where('delivery_id', $delivery->id)
                ->orderByDesc('attempt_number')
                ->first();

            $itemResponsibilities = $delivery->order
                ->orderItems()
                ->where('delivery_failure_quantity', '>', 0)
                ->whereNotNull('delivery_failure_responsibility')
                ->distinct()
                ->pluck('delivery_failure_responsibility');

            $responsibility = $itemResponsibilities->count() === 1
                ? $itemResponsibilities->first()
                : (
                    $itemResponsibilities->isEmpty()
                        ? $attempt?->responsibility
                        : null
                );

            $oldStatus = $delivery->status;

            $delivery->update([
                'status' => 'returned_to_shop',
                'returned_to_shop_at' => now(),
            ]);

            $this->event(
                $delivery,
                $oldStatus,
                'returned_to_shop',
                $actor,
                'Parcel physically received back at the shop.'
            );

            app(OrderReturnService::class)->createDeliveryFailureReturn(
                $delivery->order,
                $responsibility
            );

            return $delivery->fresh([
                'attempts',
                'events',
                'order.user',
            ]);
        }, 3);

        $result->order?->user?->notify(
            new DeliveryStatusNotification($result)
        );

        return $result;
    }


    public function regenerateOtp(
        Delivery $delivery,
        Admin $actor
    ): Delivery {
        $result = DB::transaction(function () use ($delivery, $actor) {
            $delivery = Delivery::whereKey($delivery->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($delivery->status !== 'out_for_delivery') {
                throw ValidationException::withMessages([
                    'delivery' => ['OTP can only be regenerated for an out-for-delivery parcel.'],
                ]);
            }

            $otp = (string) random_int(100000, 999999);

            $delivery->update([
                'otp_hash' => Hash::make($otp),
                'otp_expires_at' => now()->addMinutes(30),
                'otp_attempts' => 0,
                'otp_sent_at' => now(),
            ]);

            $this->event(
                $delivery,
                $delivery->status,
                $delivery->status,
                $actor,
                'Delivery OTP regenerated.'
            );

            return [
                'delivery' => $delivery->fresh(),
                'otp' => $otp,
            ];
        }, 3);

        $result['delivery']->order->user?->notify(
            new DeliveryStatusNotification(
                $result['delivery'],
                $result['otp']
            )
        );

        return $result['delivery'];
    }

    private function event(
        Delivery $delivery,
        ?string $from,
        string $to,
        ?Admin $actor = null,
        ?string $note = null
    ): void {
        DeliveryEvent::create([
            'delivery_id' => $delivery->id,
            'from_status' => $from,
            'to_status' => $to,
            'actor_type' => $actor ? get_class($actor) : null,
            'actor_id' => $actor?->id,
            'note' => $note,
        ]);
    }
}