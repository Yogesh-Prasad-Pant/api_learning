<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Str;
use Illuminate\Http\JsonResponse;
use App\Models\Shop;
use App\Models\Order;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;


class ShopController extends Controller
{
    public function index(Request $request)
    {
        $admin = $request->user('admin');

        $shops = Shop::where('admin_id', $admin->id)->get();

        return response()->json([
            'status' => 'success',
            'count' => $shops->count(),
            'data' => $shops
        ]);
    }
    public function store(Request $request)
    {
        $validatedData = $request->validate([
            'shop_name' => 'required|string|max:255|unique:shops,shop_name',
            'description' => 'required|string',
            'business_email' => 'nullable|email|max:255',
            'contact_no' => 'nullable|string|max:20',
            'address' => 'nullable|string|max:255',
            'theme_color' => 'nullable|string|max:7',
            'opening_hours' => 'nullable|array',
            'logo'           => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'cover_image'    => 'nullable|image|mimes:jpeg,png,jpg,webp|max:4096',
            'accepted_payment_methods' => 'sometimes|required|array|min:1',
            'accepted_payment_methods.*' => 'required|string|distinct|in:cod,khalti,esewa,not_supported',
        ]);
        $methods = $validatedData['accepted_payment_methods'] ?? [];
        if (
            in_array('not_supported', $methods, true)
            && count($methods) > 1
        ) {
            throw ValidationException::withMessages([
                'accepted_payment_methods' => [
                    'not_supported cannot be combined with other payment methods.',
                ],
            ]);
        }
         if ($request->hasFile('logo')) {
            $validatedData['logo'] = $request->file('logo')->store('shops/logos', 'public');
        }

        if ($request->hasFile('cover_image')) {
            $validatedData['cover_image'] = $request->file('cover_image')->store('shops/covers', 'public');
        }
        $slug = Str::slug($validatedData['shop_name']);
        $originalSlug = $slug;
        $count = 1;
        while (Shop::where('slug', $slug)->exists()) {
            $slug = "{$originalSlug}-{$count}";
            $count++;
        }

        $shop = new  Shop();
        $shop->fill($validatedData);
        $admin = $request->user('admin');
        $shop->admin_id = $admin->id;
        $shop->slug = $slug;
        $shop->status = 'pending';
        $shop->commission_rate = 0.00;
        $shop->balance = 0.00;
        $shop->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Shop application submitted successfully. Awaiting Superadmin Activation.',
            'data' => $shop
        ], 201);

    }
    public function show(Request $request)
    {
        $shop = $request->active_shop;

        return response()->json([
            'status' => 'success',
            'data'   => $shop
        ]);
    }
    public function update(Request $request)
    {
        $shop = $request->active_shop;

        $validatedData = $request->validate([
            'shop_name'        => "sometimes|required|string|max:255|unique:shops,shop_name,{$shop->id}",
            'description'      => 'nullable|string',
            'theme_color'      => 'nullable|string|max:7',
            'business_email'   => 'nullable|email|max:255',
            'contact_no'       => 'nullable|string|max:20',
            'address'          => 'nullable|string',
            'map_location'     => 'nullable|string',
            'latitude'         => 'nullable|numeric|between:-90,90',
            'longitude'        => 'nullable|numeric|between:-180,180',
            'opening_hours'    => 'nullable|array',
            'social_links'     => 'nullable|array',
            'meta_title'       => 'nullable|string|max:255',
            'meta_description' => 'nullable|string',
            'accepted_payment_methods' => 'sometimes|required|array|min:1',
            'accepted_payment_methods.*' => 'required|string|distinct|in:cod,khalti,esewa,not_supported',
        ]);
        $methods = $validatedData['accepted_payment_methods'] ?? [];
        if (
            in_array('not_supported', $methods, true)
            && count($methods) > 1
        ) {
            throw ValidationException::withMessages([
                'accepted_payment_methods' => [
                    'not_supported cannot be combined with other payment methods.',
                ],
            ]);
        }
        
        if (isset($validatedData['shop_name']) && $validatedData['shop_name'] !== $shop->shop_name) {
            $slug = Str::slug($validatedData['shop_name']);
            $originalSlug = $slug;
            $count = 1;
            while (Shop::where('slug', $slug)->where('id', '!=', $shop->id)->exists()) {
                $slug = "{$originalSlug}-{$count}";
                $count++;
            }

            $validatedData['slug'] = $slug;
        }
        $shop->update($validatedData);

        return response()->json([
            'status'  => 'success',
            'message' => 'Shop configuration updated successfully.',
            'data'    => $shop
        ]);
    }

    public function updateBranding(Request $request)
    {
        $shop = $request->active_shop;

        $request->validate([
            'logo'        => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'cover_image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:4096',
        ]);

        $updatedFields = [];
        $oldLogo = $shop->logo;
        $oldCover = $shop->cover_image;

        if ($request->hasFile('logo')) {
            $updatedFields['logo'] = $request->file('logo')->store('shops/logos', 'public');
        }

        if ($request->hasFile('cover_image')) {
            $updatedFields['cover_image'] = $request->file('cover_image')->store('shops/covers', 'public');
        }

        if (!empty($updatedFields)) {
            $shop->update($updatedFields);

            if (isset($updatedFields['logo']) && $oldLogo && Storage::disk('public')->exists($oldLogo)) {
                Storage::disk('public')->delete($oldLogo);
            }
            if (isset($updatedFields['cover_image']) && $oldCover && Storage::disk('public')->exists($oldCover)) {
                Storage::disk('public')->delete($oldCover);
            }

            $shop->refresh();
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'Branding assets updated successfully.',
            'data'    => $shop
        ]);
    }

    public function destroy(Request $request)
    {
        $shop = $request->active_shop;

        if (!$shop) {
            return response()->json([
                'status' => 'error',
                'message' => 'Shop scope missing.',
            ], 400);
        }

        $result = DB::transaction(function () use ($shop) {
            $lockedShop = Shop::whereKey($shop->id)
                ->lockForUpdate()
                ->firstOrFail();

            $shopProductIds = DB::table('shop_products')
                ->where('shop_id', $lockedShop->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id');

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

            $hasOutstandingOrders = Order::where('shop_id', $lockedShop->id)
                ->where(function ($query) use ($activeFulfillmentStatuses) {
                    $query->whereIn('status', [
                        'pending',
                        'processing',
                        'shipped',
                    ])
                    ->orWhereIn('fulfillment_status', $activeFulfillmentStatuses)
                    ->orWhere('cancel_status', 'pending')
                    ->orWhere('return_status', 'pending')
                    ->orWhere('payment_status', 'partially_refunded')
                    ->orWhere(function ($query) {
                        $query->where('status', 'delivered')
                            ->where('payment_status', 'unpaid');
                    });
                })
                ->exists();

            $hasOutstandingReturns = DB::table('order_returns as r')
                ->join('orders as o', 'o.id', '=', 'r.order_id')
                ->where('o.shop_id', $lockedShop->id)
                ->whereNotIn('r.status', ['completed', 'rejected'])
                ->exists();

            $hasOutstandingRefunds = DB::table('payment_refunds as pr')
                ->join('orders as o', 'o.id', '=', 'pr.order_id')
                ->where('o.shop_id', $lockedShop->id)
                ->where('pr.status', '!=', 'completed')
                ->exists();

            $hasOutstandingPayouts = DB::table('payout_requests')
                ->where('shop_id', $lockedShop->id)
                ->whereIn('status', ['pending', 'approved'])
                ->exists();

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
                $hasOutstandingOrders ||
                $hasOutstandingReturns ||
                $hasOutstandingRefunds ||
                $hasOutstandingPayouts ||
                $hasActiveReservations ||
                $hasUnresolvedPayments
            ) {
                return false;
            }

            $lockedShop->delete();

            return true;
        }, 3);

        if (!$result) {
            return response()->json([
                'status' => 'error',
                'message' => 'Cannot delete this shop while orders, returns, refunds, payouts, reservations, or payments remain unresolved.',
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Shop soft-deleted successfully.',
        ]);
    }

    // public function forceDelete(Request $request)
    // {
    //     $shop = $request->active_shop;

    //     $hasActiveOrders = Order::where('shop_id', $shop->id)
    //         ->whereIn('status', ['pending', 'processing', 'shipped'])
    //         ->exists();

    //     if ($hasActiveOrders) {
    //         return response()->json([
    //             'status'  => 'error',
    //             'message' => 'Cannot delete shop. Active orders (pending, processing, or shipped) are still in progress.'
    //         ], 422);
    //     }

    //     $superadmin = Admin::where('role', Admin::ROLE_SUPER_ADMIN)->first();
    //     $superadminId = $superadmin ? $superadmin->id : 1;

    //     $filesToDelete = [];

    //     DB::transaction(function () use ($shop, $superadminId, &$filesToDelete) {

    //         $products = $shop->products()->withTrashed()->get();

    //         foreach ($products as $product) {
    //             if ($product->pivot->local_image) {
    //                 $filesToDelete[] = $product->pivot->local_image;
    //             }

    //             $otherShopsCount = $product->shops()->where('shop_id', '!=', $shop->id)->count();

    //             if ($otherShopsCount === 0) {
    //                 if ($product->catalog_image) {
    //                     $filesToDelete[] = $product->catalog_image;
    //                 }
    //                 $product->forceDelete();
    //             } else {
    //                 if ($product->creator_id === $shop->admin_id || $product->shop_id === $shop->id) {
    //                     $product->creator_id = $superadminId;
    //                     $product->shop_id    = null;
    //                     $product->save();
    //                 }
    //             }
    //         }

    //         if ($shop->logo) {
    //             $filesToDelete[] = $shop->logo;
    //         }
    //         if ($shop->cover_image) {
    //             $filesToDelete[] = $shop->cover_image;
    //         }

    //         $shop->forceDelete();
    //     });
    //     foreach (array_unique($filesToDelete) as $filePath) {
    //         if (Storage::disk('public')->exists($filePath)) {
    //             Storage::disk('public')->delete($filePath);
    //         }
    //     }

    //     return response()->json([
    //         'status'  => 'success',
    //         'message' => 'Shop and all associated assets permanently deleted.'
    //     ], 200);
    // }
    //
    public function toggleOpenStatus(Request $request): JsonResponse
    {
        $shop = $request->active_shop;

        $shop->is_open = !$shop->is_open;
        $shop->save();

        return response()->json([
            'status'  => 'success',
            'is_open' => $shop->is_open,
            'message' => $shop->is_open
                ? 'Shop is now Open'
                : 'Shop is now Closed'
        ]);
    }

    public function updateStatus(Request $request, int $id)
    {
        $validated = $request->validate([
            'status' => ['required', 'in:active,inactive,suspended'],
        ]);

        $shop = DB::transaction(function () use ($id, $validated) {
            $shop = Shop::whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();

            $shop->status = $validated['status'];
            $shop->save();

            return $shop;
        }, 3);

        return response()->json([
            'status' => 'success',
            'message' => "Shop status updated to {$shop->status}.",
            'data' => $shop,
        ]);
    }

}
