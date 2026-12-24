<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Order;
use App\Models\ShopProduct;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;


class DashboardController extends Controller
{
    /**
     * Show Superadmin Control Panel metrics.
     */
    public function superIndex(): JsonResponse
    {
        return response()->json([
            'stats' => [
                'total_admin' => Admin::count(),
                'pending_kyc' => Admin::where('kyc_status', 'pending')->count(),
                'active_now'  => Admin::where('status', 'active')->count(),
                'suspended'   => Admin::where('status', 'suspended')->count(),
            ],
            'quick_links' => [
                'search_admins' => url('/api/admin/list/search'),
            ]
        ]);
    }

    /**
     * Return admin overview & shop contextual details for the logged-in admin.
     */
    public function index(Request $request): JsonResponse
    {
        $admin = $request->user();

        $shops = $admin->shops()
            ->select('id', 'shop_name', 'theme_color', 'admin_id', 'status', 'logo', 'is_open', 'rating', 'balance')
            ->get()
            ->map(function ($shop) {
                $shop->logo = $shop->logo ? asset('storage/' . $shop->logo) : null;
                return $shop;
            });

        $shopCount = $shops->count();

        return response()->json([
            'status'  => 'success',
            'message' => 'Admin Dashboard Data Fetched',
            'data'    => [
                'user' => [
                    'name'        => $admin->name,
                    'email'       => $admin->email,
                    'image'       => $admin->image ? asset('storage/' . $admin->image) : null,
                    'status'      => $admin->status,
                    'kyc'         => $admin->kyc_status,
                    'is_verified' => method_exists($admin, 'canOperate') ? $admin->canOperate() : ($admin->kyc_status === 'verified'),
                ],
                'context' => [
                    'shop_count'        => $shopCount,
                    'has_multi_shop'    => $shopCount >= 2,
                    'shops'             => $shops,
                    'can_add_more_shop' => $shopCount < 3,
                ]
            ]
        ]);
    }

    /**
     * Get aggregate statistics (Revenue, Orders, Low Stock, Balance).
     */
   
    public function getStats(Request $request): JsonResponse
    {
        $admin = $request->user();
        $shopId = $request->query('shop_id');
        $period = $request->query('period', 'daily');

        // Keep the shop query scoped to the authenticated admin.
        $shopIdsQuery = $admin->shops()
            ->select('shops.id')
            ->when($shopId, fn ($query) => $query->whereKey($shopId));

        $dateFilter = match ($period) {
            'weekly' => now()->startOfWeek(),
            'monthly' => now()->startOfMonth(),
            default => now()->startOfDay(),
        };

        // Calculate order count and delivered revenue in one query.
        $orderStats = Order::query()
            ->whereIn('shop_id', clone $shopIdsQuery)
            ->where('created_at', '>=', $dateFilter)
            ->selectRaw("
                COUNT(*) AS orders_count,
                COALESCE(
                    SUM(
                        CASE
                            WHEN status = 'delivered' THEN vendor_earning
                            ELSE 0
                        END
                    ),
                    0
                ) AS revenue
            ")
            ->first();

        $lowStock = ShopProduct::query()
            ->whereIn('shop_id', clone $shopIdsQuery)
            ->where('is_available', true)
            ->where('stock', '<=', 5)
            ->count();

        $balance = $admin->shops()
            ->when($shopId, fn ($query) => $query->whereKey($shopId))
            ->sum('balance');

        return response()->json([
            'status' => 'success',
            'data' => [
                'revenue' => number_format((float) $orderStats->revenue, 2, '.', ''),
                'orders' => (int) $orderStats->orders_count,
                'low_stock' => $lowStock,
                'balance' => number_format((float) $balance, 2, '.', ''),
            ],
        ]);
    }


    /**
     * Get chart sales trends over the last 7 days.
     */
    
    public function getChartData(Request $request): JsonResponse
    {
        $admin = $request->user();
        $shopId = $request->query('shop_id');

        $shops = $admin->shops()
            ->when($shopId, fn ($query) => $query->whereKey($shopId))
            ->get(['id', 'shop_name']);

        $shopIds = $shops->pluck('id');

        // Fetch chart points for all owned shops in one query.
        $pointsByShop = Order::query()
            ->whereIn('shop_id', $shopIds)
            ->where('created_at', '>=', now()->subDays(7))
            ->selectRaw(
                'shop_id, DATE(created_at) AS date, SUM(vendor_earning) AS total'
            )
            ->groupByRaw('shop_id, DATE(created_at)')
            ->orderBy('date')
            ->get()
            ->groupBy('shop_id');

        $chartData = $shops->map(function ($shop) use ($pointsByShop) {
            return [
                'shop_id' => $shop->id,
                'shop_name' => $shop->shop_name,
                'points' => $pointsByShop->get($shop->id, collect())->values(),
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => $chartData,
        ]);
    }


    /**
     * Get recent orders list with pagination.
     */
   
    public function getRecentOrders(Request $request): JsonResponse
    {
        $admin = $request->user();
        $shopId = $request->query('shop_id');

        $ownedShopIds = $admin->shops()->select('shops.id');

        $orders = Order::query()
            ->with('shop:id,shop_name')
            ->select(
                'id',
                'order_number',
                'shop_id',
                'total_price',
                'vendor_earning',
                'status',
                'payment_status',
                'created_at'
            )
            ->whereIn('shop_id', $ownedShopIds)
            ->when($shopId, fn ($query) => $query->where('shop_id', $shopId))
            ->latest()
            ->simplePaginate(10);

        return response()->json([
            'status' => 'success',
            'data' => $orders,
        ]);
    }


    
    
}