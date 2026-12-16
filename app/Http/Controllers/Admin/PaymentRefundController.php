<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\OrderReturn;
use App\Models\PaymentRefund;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentRefundController extends Controller
{
    /**
     * List refunds for super-admin review.
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => [
                'sometimes',
                'in:pending,processing,completed,failed',
            ],
        ]);

        $refunds = PaymentRefund::with([
            'payment',
            'order',
            'orderItem',
            'reviewedByAdmin:id,name,email',
        ])
            ->when(
                $data['status'] ?? null,
                fn ($query, $status) => $query->where('status', $status)
            )
            ->latest()
            ->paginate(20);

        return response()->json([
            'data' => $refunds,
        ]);
    }

    /**
     * View one refund.
     */
    public function show(int $id): JsonResponse
    {
        $refund = PaymentRefund::with([
            'payment',
            'order',
            'orderItem',
            'reviewedByAdmin:id,name,email',
        ])->findOrFail($id);

        return response()->json([
            'data' => $refund,
        ]);
    }

    /**
     * Process or complete/fail a refund.
     */
    public function updateStatus(
        Request $request,
        int $id
    ): JsonResponse {
        $data = $request->validate([
            'status' => [
                'required',
                'in:processing,completed,failed',
            ],
            'admin_note' => [
                'nullable',
                'string',
                'max:2000',
            ],
            'gateway_reference' => [
                'nullable',
                'string',
                'max:255',
            ],
            'gateway_response' => [
                'nullable',
                'array',
            ],
        ]);

        $admin = $request->user('admin');

        $refund = DB::transaction(function () use (
            $id,
            $data,
            $admin
        ) {
            $refund = PaymentRefund::whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();

            $allowedTransitions = [
                'pending' => ['processing'],
                'processing' => ['completed', 'failed'],
                'failed' => ['processing'],
                'completed' => [],
            ];

            $currentStatus = $refund->status;
            $newStatus = $data['status'];

            if (!in_array(
                $newStatus,
                $allowedTransitions[$currentStatus] ?? [],
                true
            )) {
                throw ValidationException::withMessages([
                    'status' => [
                        "Refund cannot move from {$currentStatus} to {$newStatus}.",
                    ],
                ]);
            }
            if ($newStatus === 'completed') {
                $existingNote = $refund->admin_note;
                $submittedNote = $data['admin_note'] ?? null;

                if ($refund->destination === 'manual_cod') {
                    if (blank($submittedNote) && blank($existingNote)) {
                        throw ValidationException::withMessages([
                            'admin_note' => [
                                'Record the manual COD refund transfer details before completing this refund.',
                            ],
                        ]);
                    }
                } elseif (in_array($refund->destination, [
                    'esewa',
                    'khalti',
                ], true)) {
                    $existingReference = $refund->gateway_reference;
                    $submittedReference = $data['gateway_reference'] ?? null;

                    if (
                        blank($submittedReference) &&
                        blank($existingReference)
                    ) {
                        throw ValidationException::withMessages([
                            'gateway_reference' => [
                                'Record the confirmed gateway refund reference before completing this refund.',
                            ],
                        ]);
                    }
                } else {
                    throw ValidationException::withMessages([
                        'destination' => [
                            'This refund destination is not supported.',
                        ],
                    ]);
                }
            }
            $refund->status = $newStatus;
            $refund->reviewed_by_admin_id = $admin->id;

            if (array_key_exists('admin_note', $data)) {
                $refund->admin_note = $data['admin_note'];
            }

            if (array_key_exists('gateway_reference', $data)) {
                $refund->gateway_reference =
                    $data['gateway_reference'];
            }

            if (array_key_exists('gateway_response', $data)) {
                $refund->gateway_response =
                    $data['gateway_response'];
            }

            if ($newStatus === 'processing') {
                $refund->processed_at = now();
                $refund->completed_at = null;
            }

            if ($newStatus === 'completed') {
                $refund->completed_at = now();
            }

            if ($newStatus === 'failed') {
                $refund->processed_at ??= now();
                $refund->completed_at = null;
            }

            $refund->save();

            // Synchronize the parent return's aggregate refund status.
            if (
                preg_match(
                    '/^return-(\d+)-item-/',
                    (string) $refund->reference_key,
                    $matches
                )
            ) {
                $return = OrderReturn::whereKey((int) $matches[1])
                    ->lockForUpdate()
                    ->first();

                if ($return) {
                    $allRefunds = PaymentRefund::where(
                        'reference_key',
                        'like',
                        "return-{$return->id}-item-%"
                    )->get();

                    $statuses = $allRefunds->pluck('status');

                    if ($statuses->every(
                        fn ($status) => $status === 'completed'
                    )) {
                        $aggregateStatus = 'completed';
                    } elseif ($statuses->every(
                        fn ($status) => $status === 'failed'
                    )) {
                        $aggregateStatus = 'failed';
                    } elseif ($statuses->contains('processing')) {
                        $aggregateStatus = 'processing';
                    } elseif ($statuses->contains('pending')) {
                        $aggregateStatus = 'pending';
                    } elseif (
                        $statuses->contains('completed') &&
                        $statuses->contains('failed')
                    ) {
                        $aggregateStatus = 'partially_completed';
                    } else {
                        $aggregateStatus = 'pending';
                    }

                    $return->update([
                        'refund_status' => $aggregateStatus,
                    ]);
                }
            }

            return $refund->fresh([
                'payment',
                'order',
                'orderItem',
                'reviewedByAdmin:id,name,email',
            ]);
        }, 3);

        return response()->json([
            'message' => "Refund status updated to {$refund->status}.",
            'data' => $refund,
        ]);
    }
}
