<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\PayoutRequest;
use App\Models\Shop;
use App\Notifications\PayoutRequestedNotification;
use App\Notifications\PayoutStatusNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

class PayoutRequestController extends Controller
{
    /**
     * List payout requests.
     *
     * Vendors see their active shop's requests.
     * Super admins can see platform-wide requests.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => [
                'sometimes',
                'nullable',
                'in:pending,approved,rejected,completed',
            ],
        ]);

        $activeShop = $request->input('active_shop');

        $payouts = PayoutRequest::forShop()
            ->with('shop:id,shop_name,admin_id')
            ->when(
                $validated['status'] ?? null,
                fn ($query, $status) => $query->where('status', $status)
            )
            ->latest()
            ->paginate(15);

        return response()->json([
            'shop_balance' => $activeShop instanceof Shop
                ? $activeShop->balance
                : null,
            'payouts' => $payouts,
        ]);
    }

    /**
     * Vendor submits a payout request.
     *
     * The requested amount is deducted from the available
     * shop balance immediately and remains reserved.
     */
    public function store(Request $request): JsonResponse
    {   
        $admin = $request->user('admin');
        if (! $admin || ! $admin->canManageBusiness()) {
            abort(403, 'Your business account is not authorized to request payouts.');
        }
        $activeShop = $request->input('active_shop');

        if (! ($activeShop instanceof Shop)) {
            throw ValidationException::withMessages([
                'shop' => ['No valid active shop context found.'],
            ]);
        }

        $validated = $request->validate([
            'amount' => [
                'required',
                'numeric',
                'decimal:0,2',
                'min:100',
            ],
            'payment_method' => [
                'required',
                'string',
                'in:ESEWA,KHALTI,BANK_TRANSFER',
            ],
            'payment_details' => [
                'required',
                'array',
                'min:1',
            ],
        ]);

        return DB::transaction(function () use ($activeShop, $validated) {
            // Lock the shop to prevent concurrent balance changes.
            $shop = Shop::query()
                ->whereKey($activeShop->id)
                ->lockForUpdate()
                ->firstOrFail();

            $amount = (float) $validated['amount'];

            if ($amount > (float) $shop->balance) {
                throw ValidationException::withMessages([
                    'amount' => [
                        "Requested amount exceeds your available shop balance of Rs. {$shop->balance}.",
                    ],
                ]);
            }

            // Preserve the existing rule: one pending request per shop.
            $hasPending = PayoutRequest::query()
                ->where('shop_id', $shop->id)
                ->where('status', 'pending')
                ->exists();

            if ($hasPending) {
                throw ValidationException::withMessages([
                    'payout' => [
                        'You already have a pending payout request under review.',
                    ],
                ]);
            }

            // Reserve the requested funds immediately.
            $shop->decrement('balance', $amount);

            $payout = PayoutRequest::create([
                'shop_id' => $shop->id,
                'amount' => $amount,
                'payment_method' => $validated['payment_method'],
                'payment_details' => $validated['payment_details'],
                'status' => 'pending',
            ]);

            $payoutId = $payout->id;

            // Notify super admins only after the transaction commits.
            DB::afterCommit(function () use ($payoutId) {
                $payout = PayoutRequest::with('shop')->find($payoutId);

                if (! $payout) {
                    return;
                }

                $superAdmins = Admin::query()
                    ->where('role', Admin::ROLE_SUPER_ADMIN)
                    ->get();

                if ($superAdmins->isNotEmpty()) {
                    Notification::send(
                        $superAdmins,
                        new PayoutRequestedNotification($payout)
                    );
                }
            });

            return response()->json([
                'message' => 'Payout request submitted successfully.',
                'new_balance' => $shop->fresh()->balance,
                'payout' => $payout->load('shop'),
            ], 201);
        });
    }

    /**
     * Super admin reviews and updates a payout request.
     *
     * Allowed transitions:
     * pending  -> approved
     * pending  -> rejected
     * approved -> completed
     * approved -> rejected
     */
    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => [
                'required',
                'string',
                'in:approved,rejected,completed',
            ],
            'admin_note' => [
                'nullable',
                'string',
                'max:500',
            ],
        ]);

        return DB::transaction(function () use ($id, $validated) {
            // Lock this payout so concurrent status changes cannot
            // refund or withdraw the same request twice.
            $payout = PayoutRequest::query()
                ->lockForUpdate()
                ->findOrFail($id);

            // Include soft-deleted shops so reserved funds can still
            // be reconciled if a shop was soft-deleted.
            $shop = Shop::withTrashed()
                ->lockForUpdate()
                ->findOrFail($payout->shop_id);

            $oldStatus = $payout->status;
            $newStatus = $validated['status'];

            $allowedTransitions = [
                'pending' => ['approved', 'rejected'],
                'approved' => ['completed', 'rejected'],
            ];

            if (! in_array(
                $newStatus,
                $allowedTransitions[$oldStatus] ?? [],
                true
            )) {
                throw ValidationException::withMessages([
                    'status' => [
                        "Transition from {$oldStatus} to {$newStatus} is not allowed.",
                    ],
                ]);
            }

            // Rejection releases the reserved amount exactly once.
            if ($newStatus === 'rejected') {
                $shop->increment('balance', $payout->amount);
            }

            // Completion records the amount actually withdrawn.
            // This does not automatically transfer money through a gateway.
            if ($newStatus === 'completed') {
                $shop->increment('total_withdrawn', $payout->amount);

                $payout->processed_at = now();
            }

            $payout->status = $newStatus;
            $payout->admin_note = $validated['admin_note']
                ?? $payout->admin_note;

            $payout->save();

            $payoutId = $payout->id;

            // Notify the vendor only after the database transaction commits.
            DB::afterCommit(function () use ($payoutId) {
                $payout = PayoutRequest::find($payoutId);

                if (! $payout) {
                    return;
                }

                $shop = Shop::withTrashed()
                    ->with('owner')
                    ->find($payout->shop_id);

                if (! $shop) {
                    return;
                }

                $payout->setRelation('shop', $shop);

                if ($shop->owner) {
                    $shop->owner->notify(
                        new PayoutStatusNotification($payout)
                    );
                }
            });

            return response()->json([
                'message' => "Payout request updated to {$newStatus} successfully.",
                'payout' => $payout->fresh('shop'),
            ]);
        });
    }
}
