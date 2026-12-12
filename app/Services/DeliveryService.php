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
use App\Services\OrderSettlementService;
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
            $this->event($delivery, null, 'ready_for_pickup', $actor, 'Delivery record created.');
        }

        return $delivery;
    }

    public function updateStatus(Delivery $delivery, string $status, Admin $actor): Delivery
    {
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

        return DB::transaction(function () use ($delivery, $status, $actor) {
            $delivery = Delivery::whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            $old = $delivery->status;

            $data = ['status' => $status];

            if ($status === 'assigned') {
                $data['assigned_admin_id'] = $actor->id;
                $data['assigned_at'] = now();
            } elseif ($status === 'picked_up') {
                $data['picked_up_at'] = now();
            } elseif ($status === 'out_for_delivery') {
                $otp = (string) random_int(100000, 999999);

                $data['otp_hash'] = Hash::make($otp);
                $data['otp_expires_at'] = now()->addMinutes(30);
                $data['otp_attempts'] = 0;
                $data['otp_sent_at'] = now();
            }

            $delivery->update($data);

            $this->event($delivery, $old, $status, $actor);

            if ($status === 'out_for_delivery') {
                $delivery->load('order.user');
                $delivery->order->user?->notify(
                    new DeliveryStatusNotification($delivery, $otp)
                );
            }

            return $delivery->fresh(['events', 'order']);
        }, 3);
    }

    public function verifyOtp(Delivery $delivery, string $otp, Admin $actor): Delivery
    {
        $result = DB::transaction(function () use ($delivery, $otp, $actor) {
            $delivery = Delivery::with('order.orderItems')
                ->whereKey($delivery->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $delivery->status !== 'out_for_delivery' ||
                !$delivery->otp_hash ||
                !$delivery->otp_expires_at ||
                $delivery->otp_expires_at->isPast()
            ) {
                return ['error' => 'The delivery OTP is missing or expired.'];
            }

            if ($delivery->otp_attempts >= 5) {
                return ['error' => 'The OTP attempt limit has been reached.'];
            }

            if (!Hash::check($otp, $delivery->otp_hash)) {
                $delivery->increment('otp_attempts');

                return ['error' => 'The delivery OTP is incorrect.'];
            }

            $delivery->update([
                'status' => 'delivered',
                'delivered_at' => now(),
                'otp_hash' => null,
                'otp_expires_at' => null,
            ]);

            $this->event($delivery, 'out_for_delivery', 'delivered', $actor, 'Delivery OTP verified.');

            $order = $delivery->order;

            $order->orderItems()
                ->where('accepted_quantity', '>', 0)
                ->update([
                    'delivered_quantity' => DB::raw('accepted_quantity'),
                    'fulfillment_status' => 'delivered',
                ]);

            $order->update([
                'status' => 'delivered',
                'fulfillment_status' => 'delivered',
                'delivered_at' => now(),
                'customer_received_at' => now(),
                'fulfillment_completed_at' => now(),
                'payment_status' => $order->payment_method === 'cod'
                    ? 'paid'
                    : $order->payment_status,
            ]);

            if ($order->payment_method === 'cod') {
                $payment = Payment::firstOrCreate(
                    ['transaction_code' => 'COD-' . $order->order_number],
                    [
                        'order_id' => $order->id,
                        'payment_method' => 'cod',
                        'amount' => $order->cod_collectible_amount ?? $order->total_price,
                        'status' => 'successful',
                        'raw_response' => ['confirmed_at_delivery' => true],
                    ]
                );

                PaymentAllocation::firstOrCreate(
                    [
                        'payment_id' => $payment->id,
                        'order_id' => $order->id,
                    ],
                    ['amount' => $payment->amount]
                );
            }

            app(OrderSettlementService::class)->settleOrder($order->fresh());

            $order->user?->notify(new DeliveryStatusNotification($delivery));

            return ['delivery' => $delivery->fresh(['events', 'order'])];
        }, 3);

        if (isset($result['error'])) {
            throw ValidationException::withMessages([
                'otp' => [$result['error']],
            ]);
        }

        return $result['delivery'];
    }

    public function recordFailedAttempt(
        Delivery $delivery,
        string $reason,
        Admin $actor,
        ?string $evidencePath = null
    ): Delivery {
        return DB::transaction(function () use ($delivery, $reason, $actor, $evidencePath) {
            $delivery = Delivery::whereKey($delivery->id)->lockForUpdate()->firstOrFail();

            if (!in_array($delivery->status, ['out_for_delivery', 'in_transit'], true)) {
                throw ValidationException::withMessages([
                    'delivery' => ['A delivery attempt cannot be recorded at this stage.'],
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
                'evidence_path' => $evidencePath,
                'actor_type' => get_class($actor),
                'actor_id' => $actor->id,
                'attempted_at' => now(),
            ]);

            $old = $delivery->status;
            $new = $attemptNumber === 2 ? 'returned_to_shop' : 'out_for_delivery';

            $delivery->update([
                'status' => $new,
                'failure_reason' => $reason,
                'returned_to_shop_at' => $attemptNumber === 2 ? now() : null,
            ]);

            $this->event($delivery, $old, $new, $actor, $reason);

            if ($attemptNumber === 2) {
                $delivery->order->update([
                    'fulfillment_status' => 'return_pending',
                ]);
            }

            $delivery->order->user?->notify(
                new DeliveryStatusNotification($delivery->fresh())
            );

            return $delivery->fresh(['attempts', 'events']);
        }, 3);
    }

    public function regenerateOtp(Delivery $delivery, Admin $actor): Delivery
    {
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

        $delivery->order->user?->notify(
            new DeliveryStatusNotification($delivery, $otp)
        );

        $this->event($delivery, $delivery->status, $delivery->status, $actor, 'Delivery OTP regenerated.');

        return $delivery->fresh();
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