<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\AdminResource;
use App\Models\Admin;
use App\Notifications\KycStatusUpdated;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AdminManagementController extends Controller
{
    /**
     * List active or soft-deleted admin accounts.
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'nullable', 'in:pending,active,suspended'],
            'kyc_status' => [
                'sometimes',
                'nullable',
                'in:not_submitted,pending,verified,rejected',
            ],
            'only_trashed' => ['sometimes', 'boolean'],
        ]);

        $query = !empty($validated['only_trashed'])
            ? Admin::onlyTrashed()
            : Admin::query();

        $admins = $query
            ->when($validated['search'] ?? null, function ($query, $search) {
                $query->where(function ($inner) use ($search) {
                    $inner->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('contact_no', 'like', "%{$search}%");
                });
            })
            ->when($validated['status'] ?? null, function ($query, $status) {
                $query->where('status', $status);
            })
            ->when($validated['kyc_status'] ?? null, function ($query, $status) {
                $query->where('kyc_status', $status);
            })
            ->latest()
            ->paginate(10);

        return AdminResource::collection($admins)->additional([
            'status' => 'success',
            'search_query' => $validated['search'] ?? null,
        ]);
    }

    /**
     * View a vendor's KYC document.
     */
    public function viewBusinessLicense($id)
    {
        return $this->viewDocument($id, 'license');
    }

    /**
     * View a vendor's private KYC document.
     */
    public function viewDocument($id, $type)
    {
        $documentMap = [
            'id_proof' => 'id_proof_path',
            'license' => 'business_license_path',
        ];

        if (!isset($documentMap[$type])) {
            return response()->json([
                'message' => 'Invalid document type.',
            ], 404);
        }

        $admin = Admin::findOrFail($id);
        $path = $admin->{$documentMap[$type]};

        if (!$path || !Storage::disk('private')->exists($path)) {
            return response()->json([
                'message' => 'Document not found.',
            ], 404);
        }

        return Storage::disk('private')->response($path, null, [
            'Content-Type' => Storage::disk('private')->mimeType($path),
            'Content-Disposition' => 'inline',
        ]);
    }

    /**
     * Update KYC review status.
     *
     * KYC verification does not automatically grant business authorization.
     * Super admins cannot have their KYC status changed through this endpoint.
     */
    public function changeKycStatus(Request $request, $id)
    {
        $validated = $request->validate([
            'status' => ['required', 'in:verified,rejected,pending'],
            'reason' => [
                'required_if:status,rejected',
                'nullable',
                'string',
                'max:255',
            ],
        ]);

        $admin = Admin::findOrFail($id);

        if ($admin->isSuperAdmin()) {
            return response()->json([
                'status' => 'error',
                'message' => 'KYC review applies to vendor accounts only.',
            ], 422);
        }

        $status = $validated['status'];
        $notes = $status === 'rejected'
            ? ($validated['reason'] ?? null)
            : null;

        DB::transaction(function () use ($admin, $status, $notes) {
            $lockedAdmin = Admin::whereKey($admin->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedAdmin->kyc_status = $status;
            $lockedAdmin->kyc_notes = $notes;

            // A non-verified KYC status always revokes business authorization.
            if ($status !== 'verified') {
                $lockedAdmin->is_verified = false;
            }

            $lockedAdmin->save();

            DB::afterCommit(function () use ($lockedAdmin, $status, $notes) {
                $lockedAdmin->notify(
                    new KycStatusUpdated($status, $notes)
                );
            });
        });

        $admin->refresh();

        return response()->json([
            'status' => 'success',
            'message' => "KYC status updated to {$status} successfully.",
            'data' => [
                'admin_id' => $admin->id,
                'kyc_status' => $admin->kyc_status,
                'is_verified' => $admin->is_verified,
                'can_manage_business' => $admin->canManageBusiness(),
            ],
        ]);
    }

    /**
     * Change a vendor account's active status.
     */
    public function changeStatus(Request $request, $id)
    {
        $validated = $request->validate([
            'status' => ['required', 'in:active,pending,suspended'],
        ]);

        $currentAdmin = $request->user('admin');
        $admin = Admin::find($id);

        if (!$admin) {
            return response()->json([
                'message' => 'Admin account not found.',
            ], 404);
        }

        if ($admin->isSuperAdmin()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Super-admin accounts cannot be changed through vendor account management.',
            ], 403);
        }

        $status = $validated['status'];

        DB::transaction(function () use ($admin, $status) {
            $lockedAdmin = Admin::whereKey($admin->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedAdmin->status = $status;

            if (in_array($status, ['pending', 'suspended'], true)) {
                $lockedAdmin->is_verified = false;
            }

            if (
                $status === 'active' &&
                $lockedAdmin->email_verified_at === null
            ) {
                $lockedAdmin->email_verified_at = now();
            }

            $lockedAdmin->save();
        });

        $admin->refresh();

        return response()->json([
            'status' => 'success',
            'message' => "Admin {$admin->name} is now {$status}.",
            'approved_by' => $currentAdmin->name,
            'data' => [
                'admin_id' => $admin->id,
                'status' => $admin->status,
                'kyc_status' => $admin->kyc_status,
                'is_verified' => $admin->is_verified,
                'can_manage_business' => $admin->canManageBusiness(),
            ],
        ]);
    }

    /**
     * Soft-delete an admin account.
     *
     * Shops are taken offline first. Accounts with active orders cannot
     * be deleted until those orders are completed or cancelled.
     */
    public function deleteAdmin(Request $request, $id = null)
    {
        $currentAdmin = $request->user('admin');
        $targetId = $id ?? $currentAdmin->id;

        $admin = Admin::find($targetId);

        if (!$admin) {
            return response()->json([
                'message' => 'Account not found.',
            ], 404);
        }

        if (
            $currentAdmin->isSuperAdmin() &&
            (int) $currentAdmin->id === (int) $targetId
        ) {
            return response()->json([
                'message' => 'Super admins cannot delete their own accounts.',
            ], 403);
        }

        if (
            !$currentAdmin->isSuperAdmin() &&
            (int) $currentAdmin->id !== (int) $targetId
        ) {
            return response()->json([
                'message' => 'Unauthorized. You cannot delete another account.',
            ], 403);
        }

        if ($admin->isSuperAdmin()) {
            return response()->json([
                'message' => 'Super-admin accounts cannot be deleted through vendor account management.',
            ], 403);
        }

        $result = DB::transaction(function () use ($admin) {
            $lockedAdmin = Admin::whereKey($admin->id)
                ->lockForUpdate()
                ->firstOrFail();

            $shopIds = $lockedAdmin->shops()
                ->lockForUpdate()
                ->pluck('id');

            // Prevent new orders while the account is being closed.

            $activeFulfillmentStatuses = [
                'pending',
                'accepted',
                'awaiting_customer_approval',
                'processing',
                'packed',
                'ready_for_pickup',
                'assigned',
                'picked_up',
                'in_transit',
                'out_for_delivery',
                'return_pending',
                'returning_to_shop',
            ];

            $hasActiveOrders = $shopIds->isNotEmpty()
                && DB::table('orders')
                    ->whereIn('shop_id', $shopIds)
                    ->whereNull('deleted_at')
                    ->where(function ($query) use ($activeFulfillmentStatuses) {
                        $query->whereIn('status', [
                            'pending',
                            'processing',
                            'shipped',
                        ])->orWhereIn(
                            'fulfillment_status',
                            $activeFulfillmentStatuses
                        );
                    })
                    ->exists();
            $hasOutstandingReturns = $shopIds->isNotEmpty()
                && DB::table('order_returns as r')
                    ->join('orders as o', 'o.id', '=', 'r.order_id')
                    ->whereIn('o.shop_id', $shopIds)
                    ->whereNotIn('r.status', ['completed', 'rejected'])
                    ->exists();

            $hasOutstandingRefunds = $shopIds->isNotEmpty()
                && DB::table('payment_refunds as pr')
                    ->join('orders as o', 'o.id', '=', 'pr.order_id')
                    ->whereIn('o.shop_id', $shopIds)
                    ->where('pr.status', '!=', 'completed')
                    ->exists();

            $hasOutstandingPayouts = $shopIds->isNotEmpty()
                && DB::table('payout_requests')
                    ->whereIn('shop_id', $shopIds)
                    ->whereIn('status', ['pending', 'approved'])
                    ->exists();

            $shopProductIds = $shopIds->isNotEmpty()
                ? DB::table('shop_products')
                    ->whereIn('shop_id', $shopIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->pluck('id')
                : collect();

            $hasActiveReservations = $shopProductIds->isNotEmpty()
                && DB::table('stock_reservations')
                    ->whereIn('shop_product_id', $shopProductIds)
                    ->where('status', 'active')
                    ->where('expires_at', '>', now())
                    ->exists();

            $hasUnresolvedPayments = $shopProductIds->isNotEmpty()
                && DB::table('checkout_group_items as cgi')
                    ->join('checkout_groups as cg', 'cg.id', '=', 'cgi.checkout_group_id')
                    ->join('payments as p', 'p.checkout_group_id', '=', 'cg.id')
                    ->whereIn('cgi.shop_product_id', $shopProductIds)
                    ->whereIn('p.status', [
                        'pending',
                        'initiating',
                        'reconciliation_required',
                    ])
                    ->exists();
            if (
                $hasActiveOrders ||
                $hasOutstandingReturns ||
                $hasOutstandingRefunds ||
                $hasOutstandingPayouts ||
                $hasActiveReservations ||
                $hasUnresolvedPayments
            ) {
                return [
                    'blocked' => true,
                    'admin' => $lockedAdmin,
                ];
            }

            // All obligations are clear. Now take the shops offline.
            $lockedAdmin->shops()->update([
                'status' => 'inactive',
                'is_open' => false,
            ]);

            $lockedAdmin->delete();

            // Revoke all active tokens after soft deletion.
            $lockedAdmin->tokens()->delete();

            return [
                'blocked' => false,
                'admin' => $lockedAdmin,
            ];
        }, 3);

        if ($result['blocked']) {
            return response()->json([
                'status' => 'warning',
                'message' => 'This account cannot be deleted while orders, returns, refunds, payouts, reservations, or payments remain unresolved. Resolve those obligations first.',
            ], 409);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'The account has been moved to the trash. Shop and order records have been preserved.',
        ]);
    }

    /**
     * Permanent deletion is intentionally disabled.
     *
     * The database uses cascading relationships between admins, shops,
     * and orders. Permanent deletion could destroy financial and order history.
     */
    public function forceDeleteAdmin($id)
    {
        return response()->json([
            'status' => 'error',
            'message' => 'Permanent admin deletion is disabled to protect shop, order, payment, and financial history. Use soft deletion instead.',
        ], 409);
    }

    /**
     * Restore a soft-deleted admin.
     *
     * Shops remain inactive until a super admin reviews and reactivates them.
     */
    public function restoreAdmin($id)
    {
        $admin = Admin::withTrashed()->find($id);

        if (!$admin) {
            return response()->json([
                'message' => 'Admin not found.',
            ], 404);
        }

        if (!$admin->trashed()) {
            return response()->json([
                'message' => 'This admin account is not deleted.',
            ], 409);
        }

        $admin->restore();

        return response()->json([
            'status' => 'success',
            'message' => "Admin {$admin->name} has been restored. Shops remain inactive until manually reviewed and reactivated.",
            'admin' => new AdminResource($admin),
        ]);
    }

    /**
     * Grant or revoke vendor business authorization.
     *
     * This is separate from account status and KYC review.
     */
    public function changeBusinessAuthorization(Request $request, $id)
    {
        $validated = $request->validate([
            'is_verified' => ['required', 'boolean'],
        ]);

        $admin = Admin::findOrFail($id);

        if ($admin->isSuperAdmin()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Business authorization applies to vendor accounts only.',
            ], 422);
        }

        $grantAuthorization = (bool) $validated['is_verified'];

        if (
            $grantAuthorization &&
            (
                $admin->status !== 'active' ||
                $admin->kyc_status !== 'verified'
            )
        ) {
            return response()->json([
                'status' => 'error',
                'message' => 'Business authorization requires an active account and verified KYC.',
            ], 422);
        }

        DB::transaction(function () use ($admin, $grantAuthorization) {
            $lockedAdmin = Admin::whereKey($admin->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Recheck eligibility after acquiring the lock.
            if (
                $grantAuthorization &&
                (
                    $lockedAdmin->status !== 'active' ||
                    $lockedAdmin->kyc_status !== 'verified'
                )
            ) {
                throw ValidationException::withMessages([
                    'is_verified' => [
                        'Business authorization requires an active account and verified KYC.',
                    ],
                ]);
            }

            $lockedAdmin->is_verified = $grantAuthorization;
            $lockedAdmin->save();
        }, 3);

        $admin->refresh();

        return response()->json([
            'status' => 'success',
            'message' => $admin->is_verified
                ? 'Business authorization granted successfully.'
                : 'Business authorization revoked successfully.',
            'data' => [
                'admin_id' => $admin->id,
                'status' => $admin->status,
                'kyc_status' => $admin->kyc_status,
                'is_verified' => $admin->is_verified,
                'can_manage_business' => $admin->canManageBusiness(),
            ],
        ]);
    }
}
